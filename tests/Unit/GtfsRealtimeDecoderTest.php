<?php

namespace Tests\Unit;

use App\Services\Kfg\GtfsRealtimeDecoder;
use PHPUnit\Framework\TestCase;
use Tests\Support\Pb;

/**
 * A GTFS-RT dekoder tesztjei (Oracle: test_gtfs_rt.pkb portja).
 */
class GtfsRealtimeDecoderTest extends TestCase
{
    private GtfsRealtimeDecoder $decoder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->decoder = new GtfsRealtimeDecoder;
    }

    public function test_feed_header_timestamp(): void
    {
        $feed = Pb::feed(1760000000, []);
        $this->assertSame(1760000000, GtfsRealtimeDecoder::extractFeedTimestamp($feed));
    }

    public function test_missing_header_throws(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->decoder->decodeFeed(Pb::l(2, 'x')); // entity header nelkul
    }

    public function test_trip_update_with_realcity_extension(): void
    {
        $feed = Pb::feed(1760000000, [
            Pb::tripUpdate('e1', ['T1', 'R1', 0, '20261019'], [
                // stop_seq=5, stop=S1, becsult indulas 1760000600, menetrendi 1760000300 (realcity ext)
                Pb::stopTimeUpdate(5, 'S1', 1760000590, 1760000600, 1760000300),
            ], 1760000001, 'VEH1'),
        ]);

        $decoded = $this->decoder->decodeFeed($feed);

        $this->assertSame('2.0', $decoded['header']['version']);
        $this->assertSame(1760000000, $decoded['header']['timestamp']);
        $this->assertCount(1, $decoded['entities']);

        $tu = $decoded['entities'][0]['trip_update'];
        $this->assertSame('T1', $tu['trip']['trip_id']);
        $this->assertSame('R1', $tu['trip']['route_id']);
        $this->assertSame('VEH1', $tu['vehicle']['id']);
        $this->assertSame(1760000001, $tu['timestamp']);

        $stu = $tu['stop_time_updates'][0];
        $this->assertSame(5, $stu['stop_sequence']);
        $this->assertSame('S1', $stu['stop_id']);
        $this->assertSame(1760000600, $stu['departure']['time']);
        $this->assertSame(1760000590, $stu['arrival']['time']);
        // a realcity kiterjesztesbol a menetrendi idopont
        $this->assertSame(1760000300, $stu['sched_departure_time']);
    }

    public function test_vehicle_position_defaults_and_position(): void
    {
        $feed = Pb::feed(1760000000, [
            Pb::vehiclePosition('e1', 'V9', 47.5, 19.05, null, 'S2', ['T2', 'R2'], 1760000050),
        ]);

        $decoded = $this->decoder->decodeFeed($feed);
        $vp = $decoded['entities'][0]['vehicle'];

        $this->assertSame('V9', $vp['vehicle']['id']);
        // current_status alapertelmezett: 0 = INCOMING_AT
        $this->assertSame(0, $vp['current_status']);
        $this->assertSame('S2', $vp['stop_id']);
        $this->assertEqualsWithDelta(47.5, $vp['position']['latitude'], 0.0001);
        $this->assertEqualsWithDelta(19.05, $vp['position']['longitude'], 0.0001);
        $this->assertSame(1760000050, $vp['timestamp']);
    }

    public function test_alert_with_translation_and_informed_entity(): void
    {
        $feed = Pb::feed(1760000000, [
            Pb::alert('a1', 'Forgalmi zavar a 4-6 villamosnal', 'R46'),
        ]);

        $decoded = $this->decoder->decodeFeed($feed);
        $alert = $decoded['entities'][0]['alert'];

        $this->assertSame('Forgalmi zavar a 4-6 villamosnal', $alert['header_text']);
        $this->assertSame('R46', $alert['informed_entities'][0]['route_id']);
    }

    public function test_corrupt_entity_bubbles_up_to_parser(): void
    {
        // hibas beagyazott uzenet: a dekoder dob, a parser entitas-szinten nyeli
        $this->expectException(\RuntimeException::class);
        $this->decoder->decodeFeed(Pb::l(1, Pb::header(1)).Pb::l(2, Pb::tag(3, 2).Pb::varint(50).'felenyilo'));
    }
}
