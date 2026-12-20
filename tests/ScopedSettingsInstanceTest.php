<?php

namespace Ahmed3bead\Settings\Tests;

use Ahmed3bead\Settings\Exceptions\CastHandlerException;
use Ahmed3bead\Settings\Tests\Models\DummyClass;
use Ahmed3bead\Settings\Tests\Models\User;
use Settings;

/**
 * for(), group() and except() return a scoped copy that keeps its scope for every call,
 * and never change the instance they were called on (including the shared facade instance).
 */
class ScopedSettingsInstanceTest extends TestCase
{
    public function test_a_kept_scoped_instance_keeps_its_model_and_group_across_calls()
    {
        $company = User::create(['name' => 'Company']);
        Settings::group('vat')->set(['vat' => 'GLOBAL']);

        $settings = $company->settings()->group('vat');
        $settings->set(['vat' => 'COMPANY', 'rate' => 'COMPANY']);

        $this->assertSame(['vat' => 'COMPANY', 'rate' => 'COMPANY'], $settings->all());
        $this->assertSame('COMPANY', $settings->get('vat'));
        $this->assertTrue($settings->exists('rate'));
        $this->assertSame(['vat' => 'GLOBAL'], Settings::group('vat')->all());
    }

    public function test_reusing_a_model_instance_for_several_group_calls_stays_on_that_model()
    {
        // The shape of SettingsService::update() and ::forget() in the application.
        $company = User::create(['name' => 'Company']);
        Settings::group('vat')->set(['vat' => 'GLOBAL', 'rate' => 'GLOBAL']);
        Settings::for($company)->group('vat')->set(['vat' => 'COMPANY', 'rate' => 'COMPANY']);

        $settings = $company->settings();
        $settings->group('vat')->set(['vat' => 'COMPANY2']);

        $this->assertSame(['vat' => 'COMPANY2', 'rate' => 'COMPANY'], $settings->group('vat')->all());

        foreach ($settings->group('vat')->all() as $key => $value) {
            $settings->group('vat')->forget($key);
        }

        $this->assertSame([], Settings::for($company)->group('vat')->all());
        $this->assertSame(['vat' => 'GLOBAL', 'rate' => 'GLOBAL'], Settings::group('vat')->all());
    }

    public function test_scoping_never_changes_the_instance_it_was_called_on()
    {
        $user = User::create(['name' => 'Alice']);
        Settings::set('k', 'global');
        Settings::for($user)->set('k', 'user');
        Settings::group('g')->set('k', 'grouped');

        $base = settings();
        $scoped = $base->for($user);
        $grouped = $scoped->group('g');

        $this->assertNotSame($base, $scoped);
        $this->assertSame('global', $base->get('k'));
        $this->assertSame('user', $scoped->get('k'));
        $this->assertNull($grouped->get('k'));
        $this->assertSame('grouped', $base->group('g')->get('k'));
    }

    public function test_an_exception_in_a_scoped_call_does_not_leak_its_scope()
    {
        $user = User::create(['name' => 'Alice']);
        Settings::set('k', 'global');
        Settings::for($user)->set('k', 'user');

        $this->app['config']->set('settings.casts', [DummyClass::class => 'not_a_valid_handler']);

        try {
            Settings::for($user)->set('x', new DummyClass);
            $this->fail('The invalid cast handler should have thrown.');
        } catch (CastHandlerException) {
        }

        $this->assertSame('global', Settings::get('k'));
    }

    public function test_a_cached_scoped_all_does_not_leak_its_scope()
    {
        $this->app['config']->set('settings.cache.enabled', true);

        $user = User::create(['name' => 'Alice']);
        Settings::set('k', 'global');
        Settings::for($user)->set('k', 'user');

        Settings::for($user)->all();
        Settings::for($user)->all(); // served from the cache

        $this->assertSame('global', Settings::get('k'));
    }

    public function test_except_is_scoped_to_its_copy()
    {
        Settings::set(['a' => 1, 'b' => 2]);

        $withoutA = Settings::except('a');

        $this->assertSame(['b' => 2], $withoutA->all());
        $this->assertSame(['b' => 2], $withoutA->all());
        $this->assertSame(['a' => 1, 'b' => 2], Settings::all());
    }
}
