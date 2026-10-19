<?php

namespace Tests\Support;

/**
 * Mini protobuf ENCODER a tesztekhez - igy kezzel epithetunk GTFS-RT
 * payloadokat, amivel a dekodert es a parsert ellenorizzuk.
 */
class Pb
{
    public static function varint(int $v): string
    {
        if ($v < 0) {
            // 64 bites kettes komplemens: 10 bajt, az utolso bajt = 0x01 (elojelbit)
            $bytes = [];
            for ($i = 0; $i < 9; $i++) {
                $bytes[] = (($v >> ($i * 7)) & 0x7F) | 0x80;
            }
            $bytes[] = 0x01;

            return implode('', array_map('chr', $bytes));
        }
        $out = '';
        do {
            $byte = $v & 0x7F;
            $v >>= 7;
            if ($v !== 0) {
                $byte |= 0x80;
            }
            $out .= chr($byte);
        } while ($v !== 0);

        return $out;
    }

    public static function tag(int $field, int $wire): string
    {
        return self::varint(($field << 3) | $wire);
    }

    /** varint mezo (wire 0) */
    public static function v(int $field, int $value): string
    {
        return self::tag($field, 0).self::varint($value);
    }

    /** hossz-kodolt mezo (wire 2): string vagy beagyazott uzenet */
    public static function l(int $field, string $bytes): string
    {
        return self::tag($field, 2).self::varint(strlen($bytes)).$bytes;
    }

    /** fixed32 (wire 5) - float */
    public static function f32(int $field, float $value): string
    {
        return self::tag($field, 5).pack('g', $value);
    }

    /** fixed64 (wire 1) - double */
    public static function f64(int $field, float $value): string
    {
        return self::tag($field, 1).pack('e', $value);
    }

    // ----- GTFS-RT epito blokkok -----

    public static function header(int $ts, string $version = '2.0'): string
    {
        return self::l(1, $version).self::v(3, $ts);
    }

    public static function tripDescriptor(string $tripId, ?string $routeId = null, ?int $directionId = null, ?string $startDate = null): string
    {
        $out = self::l(1, $tripId);
        if ($startDate !== null) {
            $out .= self::l(3, $startDate);
        }
        if ($routeId !== null) {
            $out .= self::l(5, $routeId);
        }
        if ($directionId !== null) {
            $out .= self::v(6, $directionId);
        }

        return $out;
    }

    public static function stopTimeEvent(int $time, ?int $delay = null): string
    {
        $out = '';
        if ($delay !== null) {
            $out .= self::v(1, $delay);
        }

        return $out.self::v(2, $time);
    }

    public static function stopTimeUpdate(int $stopSeq, string $stopId, ?int $arrTime, ?int $depTime, ?int $schedDepTime = null): string
    {
        $out = self::v(1, $stopSeq);
        if ($arrTime !== null) {
            $out .= self::l(2, self::stopTimeEvent($arrTime));
        }
        if ($depTime !== null) {
            $out .= self::l(3, self::stopTimeEvent($depTime));
        }
        $out .= self::l(4, $stopId);
        if ($schedDepTime !== null) {
            // realcity kiterjesztes (mezo 1006): scheduled_departure = 2
            $out .= self::l(1006, self::l(2, self::stopTimeEvent($schedDepTime)));
        }

        return $out;
    }

    public static function tripUpdate(string $entityId, array $tripDesc, array $stus = [], ?int $timestamp = null, ?string $vehicleId = null): string
    {
        $tu = self::l(1, self::tripDescriptor(...$tripDesc));
        foreach ($stus as $stu) {
            $tu .= self::l(2, $stu);
        }
        if ($vehicleId !== null) {
            $tu .= self::l(3, self::l(1, $vehicleId)); // VehicleDescriptor: id=1
        }
        if ($timestamp !== null) {
            $tu .= self::v(4, $timestamp);
        }

        return self::l(1, $entityId).self::l(3, $tu);
    }

    public static function vehiclePosition(string $entityId, string $vehicleId, float $lat, float $lon, ?int $status = 1, ?string $stopId = null, ?array $tripDesc = null, ?int $timestamp = null): string
    {
        $vp = '';
        if ($tripDesc !== null) {
            $vp .= self::l(1, self::tripDescriptor(...$tripDesc));
        }
        $vp .= self::l(2, self::f32(1, $lat).self::f32(2, $lon).self::f32(3, 90.0));
        if ($status !== null) {
            $vp .= self::v(4, $status);
        }
        if ($timestamp !== null) {
            $vp .= self::v(5, $timestamp);
        }
        if ($stopId !== null) {
            $vp .= self::l(7, $stopId);
        }
        $vp .= self::l(8, self::l(1, $vehicleId));

        return self::l(1, $entityId).self::l(4, $vp);
    }

    public static function alert(string $entityId, string $header, ?string $routeId = null): string
    {
        $alert = self::l(10, self::l(1, self::l(1, $header))); // header_text -> translation -> text
        if ($routeId !== null) {
            $alert = self::l(5, self::l(2, $routeId)).$alert; // informed_entity -> route_id
        }

        return self::l(1, $entityId).self::l(5, $alert);
    }

    public static function feed(int $ts, array $entities): string
    {
        $out = self::l(1, self::header($ts));
        foreach ($entities as $e) {
            $out .= self::l(2, $e);
        }

        return $out;
    }
}
