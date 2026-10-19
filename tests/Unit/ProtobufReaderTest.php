<?php

namespace Tests\Unit;

use App\Services\Kfg\ProtobufReader;
use PHPUnit\Framework\TestCase;
use Tests\Support\Pb;

/**
 * A protobuf wire-format olvaso tesztjei (Oracle: test_gtfs_rt.pkb portja).
 */
class ProtobufReaderTest extends TestCase
{
    public function test_varint_reading(): void
    {
        $buf = Pb::varint(300); // 0xAC 0x02
        $pos = 0;
        $this->assertSame(300, ProtobufReader::readVarint($buf, $pos, strlen($buf)));
        $this->assertSame(2, $pos);
    }

    public function test_negative_varint_two_complement(): void
    {
        // A feed a negativokat 64 bites varintkent kuldi (10 bajt)
        $buf = Pb::varint(-300);
        $pos = 0;
        $this->assertSame(-300, ProtobufReader::readVarint($buf, $pos, strlen($buf)));
    }

    public function test_varint_overrun_throws(): void
    {
        $this->expectException(\RuntimeException::class);
        $pos = 0;
        ProtobufReader::readVarint("\x80", $pos, 1); // lecimpazott varint
    }

    public function test_fixed32_float(): void
    {
        $buf = Pb::f32(1, 47.4979);
        $fields = ProtobufReader::readFields($buf);
        $this->assertCount(1, $fields);
        $this->assertEqualsWithDelta(47.4979, $fields[0]['fixed'], 0.0001);
    }

    public function test_fixed64_double(): void
    {
        $buf = Pb::f64(2, 19.040234567);
        $fields = ProtobufReader::readFields($buf);
        $this->assertEqualsWithDelta(19.040234567, $fields[0]['fixed'], 1e-9);
    }

    public function test_length_delimited_and_nested(): void
    {
        $nested = Pb::v(1, 42);
        $buf = Pb::l(5, $nested);
        $fields = ProtobufReader::readFields($buf);
        $this->assertSame(5, $fields[0]['field']);

        $inner = ProtobufReader::readFields($fields[0]['bytes']);
        $this->assertSame(1, $inner[0]['field']);
        $this->assertSame(42, $inner[0]['varint']);
    }

    public function test_truncated_length_field_throws(): void
    {
        $this->expectException(\RuntimeException::class);
        ProtobufReader::readFields(Pb::tag(1, 2).Pb::varint(10).'ro'); // 10 bajt helyett 2
    }

    public function test_unknown_wire_type_throws(): void
    {
        $this->expectException(\RuntimeException::class);
        ProtobufReader::readFields(Pb::tag(1, 3)); // SGroups nem tamogatott
    }

    public function test_zero_tag_stops_parsing(): void
    {
        $buf = Pb::v(1, 7)."\x00";
        $fields = ProtobufReader::readFields($buf);
        $this->assertCount(1, $fields);
    }
}
