<?php

namespace Ahmed3bead\Settings\Tests;

use Ahmed3bead\Settings\Tests\Models\User;
use Illuminate\Support\Facades\DB;
use Settings;

/**
 * With the cache on, every read must return what the same read returns with it off.
 * Before 2.1.2 the first default was cached for good, and a write only forgot the exact
 * key it wrote, so key lists and except() reads stayed stale.
 */
class CacheConsistencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->app['config']->set('settings.cache.enabled', true);
    }

    public function test_the_default_is_not_cached()
    {
        $this->assertSame('A', Settings::get('d', 'A'));
        $this->assertSame('B', Settings::get('d', 'B'));
        $this->assertNull(Settings::get('d'));

        Settings::set('d', 'stored');

        $this->assertSame('stored', Settings::get('d', 'B'));
    }

    public function test_a_stored_null_stays_null_as_without_the_cache()
    {
        Settings::set('n', null);

        $this->assertNull(Settings::get('n', 'default'));
        $this->assertNull(Settings::get('n', 'default'));

        $this->app['config']->set('settings.cache.enabled', false);
        $this->assertNull(Settings::get('n', 'default'));
    }

    public function test_key_list_defaults_are_applied_after_the_cache()
    {
        Settings::set('a', 1);

        $this->assertSame(['a' => 1, 'b' => 'x'], Settings::get(['a', 'b'], 'x'));
        $this->assertSame(['a' => 1, 'b' => 'y'], Settings::get(['a', 'b'], 'y'));
    }

    public function test_a_write_invalidates_key_list_reads()
    {
        Settings::set(['a' => 1, 'b' => 2]);
        $this->assertSame(['a' => 1, 'b' => 2], Settings::get(['a', 'b']));

        Settings::set('a', 99);

        $this->assertSame(['a' => 99, 'b' => 2], Settings::get(['a', 'b']));
    }

    public function test_a_forget_invalidates_key_list_reads()
    {
        Settings::set(['a' => 1, 'b' => 2]);
        $this->assertSame(['a' => 1, 'b' => 2], Settings::get(['a', 'b']));

        Settings::forget('a');

        $this->assertSame(['a' => null, 'b' => 2], Settings::get(['a', 'b']));
    }

    public function test_a_write_invalidates_except_reads()
    {
        Settings::set(['a' => 1, 'b' => 2]);
        $this->assertSame(['b' => 2], Settings::except('a')->all());

        Settings::set('b', 3);

        $this->assertSame(['b' => 3], Settings::except('a')->all());
    }

    public function test_a_write_in_one_scope_leaves_other_scopes_correct()
    {
        $user = User::create(['name' => 'Alice']);
        Settings::set('k', 'global');
        Settings::group('g')->set('k', 'grouped');
        Settings::for($user)->set('k', 'user');

        $this->assertSame('global', Settings::get('k'));
        $this->assertSame('grouped', Settings::group('g')->get('k'));
        $this->assertSame('user', Settings::for($user)->get('k'));

        Settings::for($user)->set('k', 'user2');
        Settings::group('g')->set('k', 'grouped2');

        $this->assertSame('global', Settings::get('k'));
        $this->assertSame('grouped2', Settings::group('g')->get('k'));
        $this->assertSame('user2', Settings::for($user)->get('k'));
        $this->assertSame(['k' => 'user2'], Settings::for($user)->all());
    }

    public function test_reads_are_served_from_the_cache_until_a_write()
    {
        Settings::set('k', 'v1');
        $this->assertSame('v1', Settings::get('k'));

        // Change the row behind the package's back: a cached read must not see it.
        DB::table('settings')->where('key', 'k')
            ->update(['payload' => json_encode(['__sv__' => 'changed', '__sc__' => null])]);

        $this->assertSame('v1', Settings::get('k'));

        Settings::set('other', 'x');

        $this->assertSame('changed', Settings::get('k'));
    }
}
