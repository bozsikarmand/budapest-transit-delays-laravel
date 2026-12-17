[English](hosting-oci.md) · **Magyar**

# Hostolás OCI Always Free VM-en (PostgreSQL-s verzió)

Lépésről lépésre runbook: ingyenes, 24/7-es hosztolás az OCI Always Free
keretben (4 ARM OCPU + 24 GB RAM, örökre ingyen). A teljes rendszer egy VM-en
fut Docker Compose-zal: **Laravel app (web + ütemező + worker) + Postgres**.

## 1. VM létrehozása (OCI Konzol)

1. **Compute → Instances → Create Instance**
   - Név: `kesesfigyelo-laravel`
   - Image: **Ubuntu 24.04** (aarch64)
   - Shape: **VM.Standard.A1.Flex** – 4 OCPU, 24 GB RAM (Always Free)
   - Boot volume: 50–100 GB (az első 200 GB Always Free)
   - SSH kulcs: a meglévő publikus kulcsod
   - Networking: nyilvános subnet + publikus IPv4
2. **Security List** (vagy NSG): ingress engedélyezése a **8000**-es portra
   (0.0.0.0/0, ha nyilvános az oldal; HTTPS-hez lásd a 7. pont).

## 2. Docker telepítése a VM-en

```bash
ssh ubuntu@<VM-nyilvanos-IP>
curl -fsSL https://get.docker.com | sudo sh
sudo usermod -aG docker ubuntu   # kijelentkezés/bejelentkezés után érvényes
```

## 3. Repó és .env

```bash
git clone git@github.com:bozsikarmand/budapest-transit-delays-laravel.git
cd kesesfigyelo-laravel

cp .env.example .env
php nincs a VM-en - a kulcsokat a konténerben generáljuk/generáljuk be:
```

A `.env`-ben állítsd be (a többi maradhat alapértelmezett):

```ini
APP_ENV=production
APP_URL=http://<VM-nyilvanos-IP>:8000
BKK_API_KEY=<a FUTAR kulcsod>
GROQ_API_KEY=<opcionalis, AI-asszisztens>
NTFY_TOPIC=<opcionalis, sajat topic>
DIGEST_MAIL_TO=<opcionalis>          # e-mailhez + MAIL_* beállítás kell
PG_PASSWORD=<eros-jelszo>            # a Postgres jelszava
```

> Az `APP_KEY`-et nem kell kézzel beírnod: az entrypoint az első indításkor
> generálja a `.env`-be (így az újraindítások között tartós).

## 4. Indítás

```bash
docker compose -f docker-compose.pg.yml up --build -d
```

Az első indítás: a `db` konténer `pg_isready` healthcheckére vár, aztán a
migráció + seed lefut az app konténerben (`docker/entrypoint.sh`).

## 5. Első beállítások (konténeren belül)

```bash
# VAPID kulcsok az in-app push-hoz (egyszer)
docker compose -f docker-compose.pg.yml exec app php artisan kfg:push-keys

# Statikus menetrend betöltése (egyszer, ~1-2 perc)
docker compose -f docker-compose.pg.yml exec app php artisan kfg:fetch-static

# Ellenőrzés: a gyűjtő percenként fut, a worker a `kfg` queue-t dolgozza
docker compose -f docker-compose.pg.yml logs -f app
```

## 6. Ellenőrzés

- `http://<VM-IP>:8000` – az oldal él
- `http://<VM-IP>:8000/data-quality` – a folyamatossági számláló nő
- `http://<VM-IP>:8000/api/push/key` – `{"configured":true,...}`
- Böngészőben: a navigáció „Push-értesítés itt" gombja feliratkozik

## 7. (Opcionális) HTTPS Caddy-vel, ha van domain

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

A security listben a 8000-es portot zárd le kifelé (a Caddy a belső hálón éri
el az appot), a 80/443-as portot nyisd meg. Az `APP_URL`-t írd át https-re.

## 8. Biztonsági mentés (napi pg_dump a hoston)

```cron
# crontab -e a VM-en
15 4 * * * cd /home/ubuntu/kesesfigyelo-laravel && docker compose -f docker-compose.pg.yml exec -T db pg_dump -U kfg kesesfigyelo | gzip > backups/kfg-$(date +\%F).sql.gz && ls -t backups/ | tail -n +8 | xargs -r -I{} rm backups/{}
```

(a `backups/` könyvtárat hozd létre; 7 napig tartja meg a mentéseket)

## 9. Megjegyzések

- **A konténerfájl-rendszer nem tartós**: a session-ök, logok és a queue
  üzenetek (database connection esetén a `jobs` tábla a Postgresben van,
  az megmarad). Újraindítás után a worker a schedule-zal együtt újra indul.
- **A gyűjtő úgyanaz marad**: percenkénti fetch + parse, 24/7 – az
  Adatminőség oldal ezredmásodperc-pontos folyamatossági számlálója itt is
  a 3 napos bizonyíték.
- **Always Free keret**: a 4 OCPU/24 GB ARM shape mellett a Laravel app +
  Postgres töredék erőforrást használ (a gyűjtő I/O-laza, az aggregáció
  óránkénti). Több ingyenes VM is fér még a keretbe, ha külön akarod.
