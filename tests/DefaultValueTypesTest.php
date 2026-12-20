<?php

namespace Ahmed3bead\Settings\Tests;

use Carbon\Carbon;
use Settings;

/**
 * The default returned for a missing key keeps its type. Before 2.1.1 the payload
 * stripper took string|null|array by reference, so PHP coerced scalars to strings
 * (5 → "5", true → "1", false → "") and an object default threw a TypeError.
 */
class DefaultValueTypesTest extends TestCase
{
    public function test_scalar_defaults_keep_their_type()
    {
        $this->assertSame(5, Settings::get('missing', 5));
        $this->assertSame(1.7, Settings::get('missing', 1.7));
        $this->assertSame(0.0, Settings::get('missing', 0.0));
        $this->assertTrue(Settings::get('missing', true));
        $this->assertFalse(Settings::get('missing', false));
        $this->assertSame('text', Settings::get('missing', 'text'));
        $this->assertNull(Settings::get('missing'));
    }

    public function test_object_and_array_defaults_are_returned_as_given()
    {
        $date = Carbon::parse('2026-03-01 10:00:00');

        $this->assertSame($date, Settings::get('missing', $date));
        $this->assertSame(['a' => 1, 'b' => [true, 2.5]], Settings::get('missing', ['a' => 1, 'b' => [true, 2.5]]));
    }

    public function test_multi_key_defaults_keep_their_type_next_to_stored_values()
    {
        Settings::set('stored', 10);

        $this->assertSame(['stored' => 10, 'missing' => 5], Settings::get(['stored', 'missing'], 5));
        $this->assertSame(['stored' => 10, 'missing' => false], Settings::get(['stored', 'missing'], false));
    }

    public function test_scoped_defaults_keep_their_type()
    {
        $this->assertSame(15, Settings::group('vat')->get('vat', 15));
        $this->assertTrue(Settings::group('flags')->get('enabled', true));
    }
}
