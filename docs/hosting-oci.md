**English** · [Magyar](hosting-oci.hu.md)

# Hosting on an OCI Always Free VM (PostgreSQL edition)

Step-by-step runbook: free 24/7 hosting within the OCI Always Free allowance
(4 ARM OCPUs + 24 GB RAM, free forever). The whole stack runs on one VM with
Docker Compose: **Laravel app (web + scheduler + worker) + Postgres**.

## 1. Create the VM (OCI Console)

1. **Compute → Instances → Create Instance**
   - Name: `kesesfigyelo-laravel`
   - Image: **Ubuntu 24.04** (aarch64)
   - Shape: **VM.Standard.A1.Flex** – 4 OCPUs, 24 GB RAM (Always Free)
   - Boot volume: 50–100 GB (the first 200 GB are Always Free)
   - SSH key: your existing public key
   - Networking: public subnet + public IPv4
2. **Security List** (or NSG): allow ingress on port **8000**
   (0.0.0.0/0 if the site is public; for HTTPS see step 7).

## 2. Install Docker on the VM

```bash
ssh ubuntu@<VM-nyilvanos-IP>
curl -fsSL https://get.docker.com | sudo sh
sudo usermod -aG docker ubuntu   # kijelentkezés/bejelentkezés után érvényes
```

## 3. Repository and .env

```bash
git clone git@github.com:bozsikarmand/budapest-transit-delays-laravel.git
cd kesesfigyelo-laravel

cp .env.example .env
php nincs a VM-en - a kulcsokat a konténerben generáljuk/generáljuk be:
```

(The last line above is a note, not a command: there is no PHP on the VM, so
the keys are generated inside the container.)

Set these in `.env` (the rest can stay at the defaults):

```ini
APP_ENV=production
APP_URL=http://<VM-nyilvanos-IP>:8000
BKK_API_KEY=<a FUTAR kulcsod>
GROQ_API_KEY=<opcionalis, AI-asszisztens>
NTFY_TOPIC=<opcionalis, sajat topic>
DIGEST_MAIL_TO=<opcionalis>          # e-mailhez + MAIL_* beállítás kell
PG_PASSWORD=<eros-jelszo>            # a Postgres jelszava
```

> You do not need to enter `APP_KEY` by hand: the entrypoint generates it into
> `.env` on the first start (so it persists across restarts).

## 4. Start

```bash
docker compose -f docker-compose.pg.yml up --build -d
```

The first start: the app waits for the `pg_isready` healthcheck of the `db`
container, then the migration + seed run in the app container
(`docker/entrypoint.sh`).

## 5. First settings (inside the container)

```bash
# VAPID kulcsok az in-app push-hoz (egyszer)
docker compose -f docker-compose.pg.yml exec app php artisan kfg:push-keys

# Statikus menetrend betöltése (egyszer, ~1-2 perc)
docker compose -f docker-compose.pg.yml exec app php artisan kfg:fetch-static

# Ellenőrzés: a gyűjtő percenként fut, a worker a `kfg` queue-t dolgozza
docker compose -f docker-compose.pg.yml logs -f app
```

(In order: VAPID keys for in-app push, once; loading the static timetable,
once, ~1-2 minutes; check that the collector runs every minute and the worker
processes the `kfg` queue.)

## 6. Check

- `http://<VM-IP>:8000` – the site is up
- `http://<VM-IP>:8000/data-quality` – the continuity counter is increasing
- `http://<VM-IP>:8000/api/push/key` – `{"configured":true,...}`
- In the browser: the "Push notifications here" button in the navigation
  subscribes

## 7. (Optional) HTTPS with Caddy, if you have a domain

```yaml
# caddy-compose.yml
services:
  caddy:
    image: caddy:2-alpine
    ports: ["80:80", "443:443"]
    volumes:
      - ./Caddyfile:/etc/caddy/Caddyfile:ro
      - caddy-data:/data
    restart: unless-stopped
volumes:
  caddy-data:
```

```
# Caddyfile
kesesfigyelo.example.com {
    reverse_proxy app:8000
}
```

In the security list, close port 8000 to the outside (Caddy reaches the app on
the internal network) and open ports 80/443. Change `APP_URL` to https.

## 8. Backup (daily pg_dump on the host)

```cron
# crontab -e a VM-en
15 4 * * * cd /home/ubuntu/kesesfigyelo-laravel && docker compose -f docker-compose.pg.yml exec -T db pg_dump -U kfg kesesfigyelo | gzip > backups/kfg-$(date +\%F).sql.gz && ls -t backups/ | tail -n +8 | xargs -r -I{} rm backups/{}
```

(create the `backups/` directory; backups are kept for 7 days)

## 9. Notes

- **The container file system is not persistent**: sessions, logs and queue
  messages (with the database connection the `jobs` table is in Postgres, so
  that survives). After a restart the worker starts again together with the
  scheduler.
- **The collector stays the same**: per-minute fetch + parse, 24/7 – the
  millisecond-precise continuity counter on the Data quality page is the
  3-day proof here as well.
- **Always Free allowance**: on the 4 OCPU/24 GB ARM shape the Laravel app +
  Postgres use a fraction of the resources (the collector is light on I/O, the
  aggregation runs hourly). More free VMs still fit in the allowance if you
  want them separate.
