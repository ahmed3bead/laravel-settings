<?php

namespace Ahmed3bead\Settings\Tests;

use Ahmed3bead\Settings\Exceptions\CastHandlerException;
use Ahmed3bead\Settings\Tests\Models\User;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\DB;
use Settings;

/**
 * Rows written by 1.x store every leaf as {"$value": ..., "$cast": ...};
 * 2.x writes {"__sv__": ..., "__sc__": ...}. Both must read back as the original value.
 */
class LegacyPayloadFormatTest extends TestCase
{
    protected function insertRow(string $key, mixed $payload, ?User $owner = null, ?string $group = null): void
    {
        DB::table('settings')->insert([
            'key' => $key,
            'group' => $group,
            'payload' => json_encode($payload),
            'settingable_type' => $owner ? get_class($owner) : null,
            'settingable_id' => $owner?->getKey(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    protected static function legacy(mixed $value, ?string $cast = null): array
    {
        return ['$value' => $value, '$cast' => $cast];
    }

    protected static function current(mixed $value, ?string $cast = null): array
    {
        return ['__sv__' => $value, '__sc__' => $cast];
    }

    public function test_legacy_scalar_rows_read_back_as_their_value()
    {
        $this->insertRow('string', self::legacy('dark'));
        $this->insertRow('int', self::legacy(42));
        $this->insertRow('float', self::legacy(1.5));
        $this->insertRow('true', self::legacy(true));
        $this->insertRow('false', self::legacy(false));
        $this->insertRow('null', self::legacy(null));

        $this->assertSame('dark', Settings::get('string'));
        $this->assertSame(42, Settings::get('int'));
        $this->assertSame(1.5, Settings::get('float'));
        $this->assertTrue(Settings::get('true'));
        $this->assertFalse(Settings::get('false'));
        $this->assertNull(Settings::get('null'));
    }

    public function test_current_format_rows_still_read_back_as_their_value()
    {
        $this->insertRow('string', self::current('dark'));
        $this->insertRow('int', self::current(42));

        $this->assertSame('dark', Settings::get('string'));
        $this->assertSame(42, Settings::get('int'));
    }

    public function test_legacy_nested_arrays_are_unwrapped_at_every_level()
    {
        $this->insertRow('nested', [
            'name' => self::legacy('Acme'),
            'limits' => [
                'users' => self::legacy(10),
                'flags' => [self::legacy(true), self::legacy(false)],
            ],
            'empty' => [],
        ]);

        $this->assertSame([
            'name' => 'Acme',
            'limits' => [
                'users' => 10,
                'flags' => [true, false],
            ],
            'empty' => [],
        ], Settings::get('nested'));
    }

    public function test_legacy_carbon_cast_is_resolved_at_top_level_and_nested()
    {
        $this->insertRow('date', self::legacy('2026-03-01T10:00:00+00:00', Carbon::class));
        $this->insertRow('dates', [
            'from' => self::legacy('2026-03-01T10:00:00+00:00', Carbon::class),
            'label' => self::legacy('march'),
        ]);

        $date = Settings::get('date');
        $dates = Settings::get('dates');

        $this->assertInstanceOf(Carbon::class, $date);
        $this->assertSame('2026-03-01 10:00:00', $date->format('Y-m-d H:i:s'));
        $this->assertInstanceOf(Carbon::class, $dates['from']);
        $this->assertTrue($date->equalTo($dates['from']));
        $this->assertSame('march', $dates['label']);
    }

    public function test_legacy_cast_stored_as_a_subclass_resolves_to_the_configured_parent_cast()
    {
        // 1.x stored get_class($payload) when the configured handler was an object.
        $this->insertRow('date', self::legacy('2026-03-01T10:00:00+00:00', \Illuminate\Support\Carbon::class));

        $this->assertInstanceOf(Carbon::class, Settings::get('date'));
    }

    public function test_legacy_carbon_period_cast_is_resolved()
    {
        // 1.x stored the Carbon objects themselves, which json_encode turned into ISO strings.
        $this->insertRow('period', self::legacy([
            'start' => '2026-01-01T00:00:00.000000Z',
            'end' => '2026-01-31T00:00:00.000000Z',
        ], CarbonPeriod::class));

        $period = Settings::get('period');

        $this->assertInstanceOf(CarbonPeriod::class, $period);
        $this->assertSame('2026-01-01', $period->getStartDate()->format('Y-m-d'));
        $this->assertSame('2026-01-31', $period->getEndDate()->format('Y-m-d'));
    }

    public function test_an_array_mixing_both_formats_is_fully_unwrapped()
    {
        $this->insertRow('mixed', [
            'old' => self::legacy('a'),
            'new' => self::current('b'),
            'list' => [self::legacy(1), self::current(2)],
            'dates' => [
                'old' => self::legacy('2026-03-01T10:00:00+00:00', Carbon::class),
                'new' => self::current('2026-03-02T10:00:00+00:00', Carbon::class),
            ],
        ]);

        $mixed = Settings::get('mixed');

        $this->assertSame('a', $mixed['old']);
        $this->assertSame('b', $mixed['new']);
        $this->assertSame([1, 2], $mixed['list']);
        $this->assertSame('2026-03-01', $mixed['dates']['old']->format('Y-m-d'));
        $this->assertSame('2026-03-02', $mixed['dates']['new']->format('Y-m-d'));
    }

    public function test_all_and_multi_key_get_read_legacy_and_current_rows_together()
    {
        $this->insertRow('old', self::legacy('a'));
        $this->insertRow('new', self::current('b'));

        $this->assertSame(['old' => 'a', 'new' => 'b'], Settings::all());
        $this->assertSame(['old' => 'a', 'new' => 'b', 'missing' => null], Settings::get(['old', 'new', 'missing']));
    }

    public function test_legacy_rows_owned_by_a_model_and_grouped_are_read_back()
    {
        $user = User::create(['name' => 'Alice']);

        $this->insertRow('theme', self::legacy('dark'), $user);
        $this->insertRow('theme', self::legacy('light'), $user, 'mobile');

        $this->assertSame('dark', $user->settings()->get('theme'));
        $this->assertSame('light', $user->settings()->group('mobile')->get('theme'));
    }

    public function test_writing_over_a_legacy_row_replaces_it_in_the_current_format()
    {
        $this->insertRow('theme', self::legacy('dark'));

        $this->assertSame('dark', Settings::get('theme'));

        Settings::set('theme', 'light');

        $this->assertSame('light', Settings::get('theme'));
        $this->assertSame(1, DB::table('settings')->where('key', 'theme')->count());
        $this->assertSame(
            self::current('light'),
            json_decode(DB::table('settings')->where('key', 'theme')->value('payload'), true)
        );
    }

    public function test_user_data_with_envelope_keys_in_a_legacy_row_stays_user_data()
    {
        // 1.x wrapped each leaf, so the user's own '$cast' key holds an envelope, not a class name.
        $this->insertRow('config', [
            '$value' => self::legacy('user_value'),
            '$cast' => self::legacy('user_cast'),
        ]);

        $this->assertSame(['$value' => 'user_value', '$cast' => 'user_cast'], Settings::get('config'));
    }

    public function test_unknown_legacy_cast_throws()
    {
        $this->insertRow('date', self::legacy('x', 'App\\Unknown\\Type'));

        $this->expectException(CastHandlerException::class);

        Settings::get('date');
    }
}
