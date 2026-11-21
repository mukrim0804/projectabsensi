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

    public function test_preset_coordinates_match_expected_distances(): void
    {
        $officeLat = -5.1476650;
        $officeLng = 119.4327310;

        // Preset 1: Dalam Kantor (~15m)
        $inOffice = $this->calculator->distanceMeters($officeLat, $officeLng, -5.1475696, 119.4328267);
        $this->assertGreaterThanOrEqual(14.0, $inOffice);
        $this->assertLessThanOrEqual(16.0, $inOffice);

        // Preset 2: Luar Radius (~150m)
        $outsideRadius = $this->calculator->distanceMeters($officeLat, $officeLng, -5.1467108, 119.4336890);
        $this->assertGreaterThanOrEqual(149.0, $outsideRadius);
        $this->assertLessThanOrEqual(151.0, $outsideRadius);

        // Preset 3: Luar Kota (~5000m)
        $outOfTown = $this->calculator->distanceMeters($officeLat, $officeLng, -5.1158695, 119.4646553);
        $this->assertGreaterThanOrEqual(4980.0, $outOfTown);
        $this->assertLessThanOrEqual(5020.0, $outOfTown);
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
