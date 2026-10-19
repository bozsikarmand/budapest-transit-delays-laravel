<?php

namespace App\Services\Kfg;

/**
 * GTFS-Realtime feed dekoder (Oracle: kfg_gtfs_rt csomag portja).
 *
 * gtfs-realtime.proto v2.0 mezoszamok + a BKK realcity kiterjesztes
 * (gtfs-realtime-realcity.proto, StopTimeUpdate mezo 1006):
 *   extension 1006 (LEN) = { scheduled_arrival = 1 (StopTimeEvent),
 *                            scheduled_departure = 2 (StopTimeEvent) }
 * A BKK a StopTimeEvent-ben NEM kuldi a delay mezot - a menetrendi
 * idopontokat a realcity kiterjesztes adja, a kesest igy szamoljuk:
 *   keses_mp = becsult indulas (departure.time) - menetrendi indulas
 */
class GtfsRealtimeDecoder
{
    /** Egy dekodolt entitas tipusai (asszocialis tombok). */
    public array $header = [];

    /** @var array<int, array> */
    public array $entities = [];

    /**
     * FeedMessage dekodolasa.
     *
     * @return array{header: array{version:?string, timestamp:?int, incrementality:?int}, entities: array<int, array>}
     */
    public function decodeFeed(string $payload): array
    {
        $top = ProtobufReader::readFields($payload);

        $headerBytes = self::fBlob($top, 1);
        if ($headerBytes === null) {
            throw new \RuntimeException('GTFS-RT: hianyzik a FeedHeader (mezo 1)');
        }

        $header = $this->decodeHeader($headerBytes);

        $entities = [];
        $count = self::fCount($top, 2);
        for ($i = 1; $i <= $count; $i++) {
            $entityBytes = self::fBlob($top, 2, $i);
            if ($entityBytes === null || $entityBytes === '') {
                continue;
            }
            $entities[] = $this->decodeEntity($entityBytes);
        }

        return ['header' => $header, 'entities' => $entities];
    }

    /** Csak a fejlec timestampje (deduphoz, meg tarolas elott). */
    public static function extractFeedTimestamp(string $payload): ?int
    {
        try {
            $top = ProtobufReader::readFields($payload);
            $headerBytes = self::fBlob($top, 1);
            if ($headerBytes === null) {
                return null;
            }
            $header = ProtobufReader::readFields($headerBytes);

            return self::fVarint($header, 3);
        } catch (\Throwable) {
            return null;
        }
    }

    private function decodeHeader(string $bytes): array
    {
        $fields = ProtobufReader::readFields($bytes);

        return [
            'version' => self::fString($fields, 1),
            'incrementality' => self::fVarint($fields, 2),
            'timestamp' => self::fVarint($fields, 3),
        ];
    }

    private function decodeEntity(string $bytes): array
    {
        $f = ProtobufReader::readFields($bytes);

        $entity = [
            'entity_id' => self::fString($f, 1),
            'is_deleted' => self::fVarint($f, 2) ?? 0,
            'trip_update' => null,
            'vehicle' => null,
            'alert' => null,
        ];

        if (($b = self::fBlob($f, 3)) !== null) {
            $entity['trip_update'] = $this->decodeTripUpdate($b);
        }
        if (($b = self::fBlob($f, 4)) !== null) {
            $entity['vehicle'] = $this->decodeVehiclePosition($b);
        }
        if (($b = self::fBlob($f, 5)) !== null) {
            $entity['alert'] = $this->decodeAlert($b);
        }

        return $entity;
    }

    /** TripDescriptor: trip_id=1, start_time=2, start_date=3, schedule_relationship=4, route_id=5, direction_id=6 */
    private function decodeTripDescriptor(string $bytes): array
    {
        $f = ProtobufReader::readFields($bytes);

        return [
            'trip_id' => self::fString($f, 1),
            'start_time' => self::fString($f, 2),
            'start_date' => self::fString($f, 3),
            'schedule_relationship' => self::fVarint($f, 4),
            'route_id' => self::fString($f, 5),
            'direction_id' => self::fVarint($f, 6),
        ];
    }

    /** VehicleDescriptor: id=1, label=2, license_plate=3 */
    private function decodeVehicleDescriptor(string $bytes): array
    {
        $f = ProtobufReader::readFields($bytes);

        return [
            'id' => self::fString($f, 1),
            'label' => self::fString($f, 2),
            'license_plate' => self::fString($f, 3),
        ];
    }

    /**
     * Position: latitude=1, longitude=2, bearing=3, speed=4 (mind fixed, wire 1/5).
     * Megjegyzes: a hivatalos proto szerint a 4=odometer (double) es 5=speed (float) -
     * a referencia-implementacio (kfg_gtfs_rt.pkb) a 4-es mezot olvassa speed-nek,
     * a portolas ezt hiven koveti (a metrikaak a speed-et nem hasznaljak).
     */
    private function decodePosition(string $bytes): array
    {
        $f = ProtobufReader::readFields($bytes);

        return [
            'latitude' => self::fFixed($f, 1),
            'longitude' => self::fFixed($f, 2),
            'bearing' => self::fFixed($f, 3),
            'speed' => self::fFixed($f, 4),
        ];
    }

    /** StopTimeEvent: delay=1, time=2, uncertainty=3 (varint, elojeles 64 bites) */
    private function decodeStopTimeEvent(string $bytes): array
    {
        $f = ProtobufReader::readFields($bytes);

        return [
            'delay' => self::signed(self::fVarint($f, 1)),
            'time' => self::signed(self::fVarint($f, 2)),
            'uncertainty' => self::signed(self::fVarint($f, 3)),
        ];
    }

    /**
     * StopTimeUpdate: stop_sequence=1, arrival=2, departure=3, stop_id=4,
     * schedule_relationship=5, realcity kiterjesztes=1006.
     */
    private function decodeStopTimeUpdate(string $bytes): array
    {
        $f = ProtobufReader::readFields($bytes);

        $stu = [
            'stop_sequence' => self::fVarint($f, 1),
            'arrival' => null,
            'departure' => null,
            'stop_id' => self::fString($f, 4),
            'schedule_relationship' => self::fVarint($f, 5),
            'sched_arrival_time' => null,
            'sched_departure_time' => null,
        ];

        if (($b = self::fBlob($f, 2)) !== null) {
            $stu['arrival'] = $this->decodeStopTimeEvent($b);
        }
        if (($b = self::fBlob($f, 3)) !== null) {
            $stu['departure'] = $this->decodeStopTimeEvent($b);
        }

        // realcity kiterjesztes: scheduled_arrival=1, scheduled_departure=2 (StopTimeEvent)
        if (($b = self::fBlob($f, 1006)) !== null) {
            $ext = ProtobufReader::readFields($b);
            if (($sa = self::fBlob($ext, 1)) !== null) {
                $stu['sched_arrival_time'] = $this->decodeStopTimeEvent($sa)['time'];
            }
            if (($sd = self::fBlob($ext, 2)) !== null) {
                $stu['sched_departure_time'] = $this->decodeStopTimeEvent($sd)['time'];
            }
        }

        return $stu;
    }

    /** TripUpdate: trip=1, stop_time_update=2 (rep.), vehicle=3, timestamp=4, delay=5 */
    private function decodeTripUpdate(string $bytes): array
    {
        $f = ProtobufReader::readFields($bytes);

        $tu = [
            'trip' => null,
            'vehicle' => null,
            'timestamp' => self::signed(self::fVarint($f, 4)),
            'delay' => self::signed(self::fVarint($f, 5)),
            'stop_time_updates' => [],
        ];

        if (($b = self::fBlob($f, 1)) !== null) {
            $tu['trip'] = $this->decodeTripDescriptor($b);
        }
        if (($b = self::fBlob($f, 3)) !== null) {
            $tu['vehicle'] = $this->decodeVehicleDescriptor($b);
        }

        $count = self::fCount($f, 2);
        for ($i = 1; $i <= $count; $i++) {
            $stuBytes = self::fBlob($f, 2, $i);
            if ($stuBytes === null) {
                continue;
            }
            $tu['stop_time_updates'][] = $this->decodeStopTimeUpdate($stuBytes);
        }

        return $tu;
    }

    /**
     * VehiclePosition: trip=1, position=2, current_stop_sequence=3, current_status=4
     * (alapertelmezett: 0 = INCOMING_AT), timestamp=5, congestion_level=6,
     * stop_id=7, vehicle=8, occupancy_status=9.
     */
    private function decodeVehiclePosition(string $bytes): array
    {
        $f = ProtobufReader::readFields($bytes);

        $vp = [
            'trip' => null,
            'position' => null,
            'current_stop_sequence' => self::fVarint($f, 3),
            'current_status' => self::fVarint($f, 4) ?? 0,
            'timestamp' => self::signed(self::fVarint($f, 5)),
            'congestion_level' => self::fVarint($f, 6),
            'stop_id' => self::fString($f, 7),
            'vehicle' => null,
            'occupancy_status' => self::fVarint($f, 9),
        ];

        if (($b = self::fBlob($f, 1)) !== null) {
            $vp['trip'] = $this->decodeTripDescriptor($b);
        }
        if (($b = self::fBlob($f, 2)) !== null) {
            $vp['position'] = $this->decodePosition($b);
        }
        if (($b = self::fBlob($f, 8)) !== null) {
            $vp['vehicle'] = $this->decodeVehicleDescriptor($b);
        }

        return $vp;
    }

    /** Alert: active_period=1 (rep.), informed_entity=5 (rep.), cause=6, effect=7, header_text=10, description_text=11 */
    private function decodeAlert(string $bytes): array
    {
        $f = ProtobufReader::readFields($bytes);

        $alert = [
            'active_periods' => [],
            'informed_entities' => [],
            'cause' => self::fVarint($f, 6),
            'effect' => self::fVarint($f, 7),
            'header_text' => null,
            'description_text' => null,
        ];

        $count = self::fCount($f, 1);
        for ($i = 1; $i <= $count; $i++) {
            $b = self::fBlob($f, 1, $i);
            if ($b === null) {
                continue;
            }
            $tr = ProtobufReader::readFields($b); // TimeRange: start=1, end=2
            $alert['active_periods'][] = [
                'start_ts' => self::fVarint($tr, 1),
                'end_ts' => self::fVarint($tr, 2),
            ];
        }

        $count = self::fCount($f, 5);
        for ($i = 1; $i <= $count; $i++) {
            $b = self::fBlob($f, 5, $i);
            if ($b === null) {
                continue;
            }
            $es = ProtobufReader::readFields($b); // EntitySelector: agency_id=1, route_id=2, route_type=3, trip=4, stop_id=5
            $entity = [
                'agency_id' => self::fString($es, 1),
                'route_id' => self::fString($es, 2),
                'route_type' => self::fVarint($es, 3),
                'trip_id' => null,
                'stop_id' => self::fString($es, 5),
            ];
            if (($tb = self::fBlob($es, 4)) !== null) {
                try {
                    $entity['trip_id'] = $this->decodeTripDescriptor($tb)['trip_id'];
                } catch (\Throwable) {
                    // serult informed entity: kihagyjuk, az alert tobbi resze megmarad
                }
            }
            $alert['informed_entities'][] = $entity;
        }

        if (($b = self::fBlob($f, 10)) !== null) {
            $alert['header_text'] = $this->decodeTranslatedString($b);
        }
        if (($b = self::fBlob($f, 11)) !== null) {
            $alert['description_text'] = $this->decodeTranslatedString($b);
        }

        return $alert;
    }

    /** TranslatedString: translation=1 (rep.); az elso nemures szoveget adjuk vissza. */
    private function decodeTranslatedString(string $bytes): ?string
    {
        try {
            $f = ProtobufReader::readFields($bytes);
            $count = self::fCount($f, 1);
            for ($i = 1; $i <= $count; $i++) {
                $b = self::fBlob($f, 1, $i);
                if ($b === null) {
                    continue;
                }
                $t = ProtobufReader::readFields($b); // Translation: text=1, language=2
                $text = self::fString($t, 1);
                if ($text !== null && $text !== '') {
                    return $text;
                }
            }
        } catch (\Throwable) {
            // serult forditast kihagyjuk, az alert nem fullad bele
        }

        return null;
    }

    // ----- mezo-segedfuggvenyek (kfg_gtfs_rt.f_varint / f_fixed / f_blob portja) -----

    public static function fCount(array $fields, int $no): int
    {
        $n = 0;
        foreach ($fields as $f) {
            if ($f['field'] === $no) {
                $n++;
            }
        }

        return $n;
    }

    public static function fVarint(array $fields, int $no, int $occurrence = 1): ?int
    {
        $cnt = 0;
        foreach ($fields as $f) {
            if ($f['field'] === $no) {
                $cnt++;
                if ($cnt === $occurrence) {
                    return $f['varint'];
                }
            }
        }

        return null;
    }

    public static function fFixed(array $fields, int $no, int $occurrence = 1): ?float
    {
        $cnt = 0;
        foreach ($fields as $f) {
            if ($f['field'] === $no) {
                $cnt++;
                if ($cnt === $occurrence) {
                    return $f['fixed'];
                }
            }
        }

        return null;
    }

    public static function fBlob(array $fields, int $no, int $occurrence = 1): ?string
    {
        $cnt = 0;
        foreach ($fields as $f) {
            if ($f['field'] === $no) {
                $cnt++;
                if ($cnt === $occurrence) {
                    return $f['bytes'];
                }
            }
        }

        return null;
    }

    public static function fString(array $fields, int $no, int $occurrence = 1): ?string
    {
        $bytes = self::fBlob($fields, $no, $occurrence);
        if ($bytes === null) {
            return null;
        }
        // UTF-8 (a PL/SQL-ben AL32UTF8 konverzio)
        if (mb_check_encoding($bytes, 'UTF-8')) {
            return $bytes;
        }

        return mb_convert_encoding($bytes, 'UTF-8', 'UTF-8');
    }

    /** 64 bites kettes komplemens elojelkezeles (a feed a negativokat 64 bites varintkent kuldi). */
    private static function signed(?int $v): ?int
    {
        return $v; // PHP int mar eleve 64 bites elojeles; a readVarint igy tarolja
    }
}
