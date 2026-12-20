<?php

namespace Ahmed3bead\Settings\Tests;

use Ahmed3bead\Settings\Exceptions\CastHandlerException;
use Ahmed3bead\Settings\Tests\Models\DummyClass;
use Ahmed3bead\Settings\Tests\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Settings;

class WriteIntegrityTest extends TestCase
{
    public function test_a_key_list_is_stored_entirely_or_not_at_all()
    {
        $this->app['config']->set('settings.casts', [DummyClass::class => 'not_a_valid_handler']);

        try {
            Settings::set(['first' => 'stored?', 'second' => new DummyClass]);
            $this->fail('The invalid cast handler should have thrown.');
        } catch (CastHandlerException) {
        }

        $this->assertSame(0, DB::table('settings')->count());
        $this->assertFalse(Settings::exists('first'));
    }

    public function test_duplicate_rows_read_back_the_newest_and_a_write_updates_them_all()
    {
        // Tables without a NULL-safe unique key (MySQL treats NULLs as distinct) can hold these.
        $this->dropUniqueIndex();
        $user = User::create(['name' => 'Alice']);

        foreach (['old', 'new'] as $value) {
            DB::table('settings')->insert(['key' => 'k', 'group' => null, 'payload' => json_encode(['__sv__' => $value, '__sc__' => null])]);
            DB::table('settings')->insert([
                'key' => 'k', 'group' => 'g', 'settingable_type' => User::class, 'settingable_id' => $user->getKey(),
                'payload' => json_encode(['__sv__' => $value, '__sc__' => null]),
            ]);
        }

        $this->assertSame('new', Settings::get('k'));
        $this->assertSame(['k' => 'new'], Settings::all());
        $this->assertSame('new', Settings::for($user)->group('g')->get('k'));

        Settings::set('k', 'written');

        $this->assertSame('written', Settings::get('k'));
        $this->assertSame(
            [json_encode(['__sv__' => 'written', '__sc__' => null])],
            array_unique(DB::table('settings')->where('key', 'k')->whereNull('group')->pluck('payload')->all())
        );
        $this->assertSame('new', Settings::for($user)->group('g')->get('k'));
    }

    public function test_a_value_that_cannot_be_encoded_throws_instead_of_storing_garbage()
    {
        $this->expectException(\JsonException::class);

        try {
            Settings::set('bad', "\xB1\x31");
        } finally {
            $this->assertSame(0, DB::table('settings')->count());
        }
    }

    public function test_an_object_cast_handler_that_is_not_castable_gets_a_clear_exception()
    {
        $this->app['config']->set('settings.casts', [DummyClass::class => new \stdClass]);

        $this->expectException(CastHandlerException::class);
        $this->expectExceptionMessage('Cast handler stdClass is invalid.');

        Settings::set('x', new DummyClass);
    }

    private function dropUniqueIndex(): void
    {
        Schema::table('settings', function ($table) {
            $table->dropUnique('settings_unique');
        });
    }
}
