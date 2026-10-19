<?php

namespace App\Services\Kfg;

/**
 * Pure-PHP protobuf wire-format olvaso (a kezzel irt PL/SQL dekoder,
 * kfg_gtfs_rt.pkb portja). Csak annyit dekodol, amennyi a GTFS-RT-hez kell:
 * varint, fixed64, fixed32, hossz-kodolt (string/bytes/beagyazott uzenet).
 *
 * A dekoder NEM ismeri a .proto semat - a GtfsRealtimeDecoder kepezi le
 * a mezoket. A wire format hibas soroknal kivetelt dob, a hivo naplozza.
 */
class ProtobufReader
{
    public const WIRE_VARINT = 0;

    public const WIRE_FIXED64 = 1;

    public const WIRE_LENGTH = 2;

    public const WIRE_FIXED32 = 5;

    /**
     * A buffer osszes mezojet dekodolja.
     *
     * @return array<int, array{field:int, wire:int, varint:?int, fixed:?float, bytes:?string}>
     */
    public static function readFields(string $buffer): array
    {
        $fields = [];
        $len = strlen($buffer);
        $pos = 0;

        while ($pos < $len) {
            $tag = self::readVarint($buffer, $pos, $len);
            if ($tag === 0) {
                break; // nulla tag = vege / padding
            }
            $fieldNo = $tag >> 3;
            $wireType = $tag & 0x07;

            switch ($wireType) {
                case self::WIRE_VARINT:
                    $fields[] = ['field' => $fieldNo, 'wire' => $wireType, 'varint' => self::readVarint($buffer, $pos, $len), 'fixed' => null, 'bytes' => null];
                    break;
                case self::WIRE_FIXED64:
                    $fields[] = ['field' => $fieldNo, 'wire' => $wireType, 'varint' => null, 'fixed' => self::readFixed64($buffer, $pos, $len), 'bytes' => null];
                    break;
                case self::WIRE_LENGTH:
                    $byteLen = self::readVarint($buffer, $pos, $len);
                    if ($pos + $byteLen > $len) {
                        throw new \RuntimeException("Protobuf: a mezo ({$fieldNo}) tulnyulik a bufferen");
                    }
                    $fields[] = ['field' => $fieldNo, 'wire' => $wireType, 'varint' => null, 'fixed' => null, 'bytes' => substr($buffer, $pos, $byteLen)];
                    $pos += $byteLen;
                    break;
                case self::WIRE_FIXED32:
                    $fields[] = ['field' => $fieldNo, 'wire' => $wireType, 'varint' => null, 'fixed' => self::readFixed32($buffer, $pos, $len), 'bytes' => null];
                    break;
                default:
                    throw new \RuntimeException("Protobuf: nem tamogatott wire type ({$wireType}) a {$fieldNo}. mezoben");
            }
        }

        return $fields;
    }

    /** Varint olvasasa; $pos referencia szerint mozdul. 64 bites ertek. */
    public static function readVarint(string $buffer, int &$pos, int $len): int
    {
        $result = 0;
        $shift = 0;

        while (true) {
            if ($pos >= $len) {
                throw new \RuntimeException('Protobuf: varint tulnyulik a bufferen');
            }
            $byte = ord($buffer[$pos]);
            $pos++;

            if ($shift < 64) {
                // 64 bites elojeles egesz: a 64. bit folotti resz eldobhato
                $chunk = $byte & 0x7F;
                if ($shift <= 56) {
                    $result |= $chunk << $shift;
                } else {
                    // 63. bit folotti darab - PHP int mar tulcsordulna
                    $result |= ($chunk & 0x01) << 63;
                }
            }

            if (($byte & 0x80) === 0) {
                break;
            }
            $shift += 7;
            if ($shift >= 70) {
                throw new \RuntimeException('Protobuf: tul hosszu varint');
            }
        }

        return $result;
    }

    /** fixed64 -> binary double (little endian) */
    public static function readFixed64(string $buffer, int &$pos, int $len): float
    {
        if ($pos + 8 > $len) {
            throw new \RuntimeException('Protobuf: fixed64 tulnyulik a bufferen');
        }
        $value = unpack('e', $buffer, $pos)[1]; // 'e' = little endian double
        $pos += 8;

        return $value;
    }

    /** fixed32 -> float (little endian) */
    public static function readFixed32(string $buffer, int &$pos, int $len): float
    {
        if ($pos + 4 > $len) {
            throw new \RuntimeException('Protobuf: fixed32 tulnyulik a bufferen');
        }
        $value = unpack('g', $buffer, $pos)[1]; // 'g' = little endian float
        $pos += 4;

        return $value;
    }

    /** Zigzag-dekodolas (sint32/sint64) */
    public static function zigzag(int $n): int
    {
        return ($n >> 1) ^ -($n & 1);
    }
}
