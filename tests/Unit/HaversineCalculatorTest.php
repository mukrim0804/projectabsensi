<?php

namespace Tests\Unit;

use App\Services\HaversineCalculator;
use PHPUnit\Framework\TestCase;

class HaversineCalculatorTest extends TestCase
{
    private HaversineCalculator $calculator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->calculator = new HaversineCalculator();
    }

    public function test_distance_between_identical_points_is_zero(): void
    {
        $distance = $this->calculator->distanceMeters(-5.1476650, 119.4327310, -5.1476650, 119.4327310);

        $this->assertSame(0.0, $distance);
    }

    public function test_destination_point_places_simulated_office_at_exact_distance(): void
    {
        $anchorLat = -6.2087634;
        $anchorLng = 106.8455990;

        foreach ([15.0, 150.0, 5000.0] as $targetMeters) {
            $dest = $this->calculator->destinationPoint($anchorLat, $anchorLng, $targetMeters, 45.0);
            $actual = $this->calculator->distanceMeters(
                $anchorLat,
                $anchorLng,
                $dest['latitude'],
                $dest['longitude']
            );

            $this->assertEqualsWithDelta($targetMeters, $actual, 0.5);
        }
    }

    public function test_coordinate_bounds_validation(): void
    {
        $this->assertTrue($this->calculator->isValidCoordinate(-5.1476650, 119.4327310));
        $this->assertTrue($this->calculator->isValidCoordinate(90.0, -180.0));
        $this->assertTrue($this->calculator->isValidCoordinate(-90.0, 180.0));

        $this->assertFalse($this->calculator->isValidCoordinate(90.0000001, 119.0));
        $this->assertFalse($this->calculator->isValidCoordinate(-95.0, 119.0));
        $this->assertFalse($this->calculator->isValidCoordinate(-5.0, 180.5));
        $this->assertFalse($this->calculator->isValidCoordinate(-5.0, -181.0));
        $this->assertFalse($this->calculator->isValidCoordinate(NAN, 119.0));
        $this->assertFalse($this->calculator->isValidCoordinate(-5.0, INF));
    }
}
