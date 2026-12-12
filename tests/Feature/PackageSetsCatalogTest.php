<?php

namespace Tests\Feature;

use App\Models\Facet;
use App\Models\User;
use App\Support\DefaultsPreview;
use App\Support\Resolver;
use Database\Seeders\BlueprintSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PackageSetsCatalogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(BlueprintSeeder::class);
    }

    private function pythonSet(User $user): Facet
    {
        $this->actingAs($user)->post('/package-sets', ['name' => 'Plots', 'visibility' => 'private', 'language' => 'python', 'packages' => "numpy\nmatplotlib", 'requirements' => 'Nothing outside Python.'])
            ->assertSessionHasNoErrors();

        return Facet::where('user_id', $user->id)->where('kind', 'package_set')->where('key', 'plots')->sole();
    }

    public function test_the_catalog_starts_at_the_preferred_language_and_says_how_much_each_set_adds(): void
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'project_defaults' => ['language' => 'python']]);
        $this->pythonSet($user);

        $this->actingAs($user)->get('/package-sets')->assertInertia(fn (Assert $page) => $page
            ->component('Pieces/PackageSets')
            ->where('language', 'python')
            // Framework's sets, small general ones first, then yours
            ->where('sets.0.key', 'tidy-core')
            ->where('sets.1.language', ['r'])
            ->where('sets.3.language', ['python'])
            ->where('sets.3.packages', fn ($packages) => collect($packages)->contains('name', 'pandas'))
            ->where('sets.31.language', ['python'])
            ->where('sets.31.requirements', 'Nothing outside Python.')
            ->where('sets.31.packages.0.source', 'pypi'));

        // Framework's Stata sets install from SSC
        $stata = User::factory()->create(['email_verified_at' => now(), 'project_defaults' => ['language' => 'stata']]);
        $this->actingAs($stata)->get('/package-sets')->assertInertia(fn (Assert $page) => $page->where('language', 'stata')
            ->where('sets.23.key', 'stata-tables')->where('sets.23.language', ['stata'])->where('sets.23.packages.0.source', 'ssc'));
    }

    public function test_a_package_set_names_its_language_and_isnt_installed_for_another(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $this->actingAs($user)->post('/package-sets', ['name' => 'Anything', 'visibility' => 'private', 'packages' => 'numpy'])->assertSessionHasErrors('language');
        $this->actingAs($user)->post('/package-sets', ['name' => 'Anything', 'visibility' => 'private', 'language' => 'stata', 'packages' => 'reghdfe'])->assertSessionHasNoErrors();

        $stataSet = Facet::where('user_id', $user->id)->where('key', 'anything')->sole();
        $stataResolved = (new Resolver($user))->resolve(['name' => 'Stata', 'language' => 'stata', 'package_sets' => [$stataSet->handle]]);
        // fw releases before Stata packages get the names in a file and no package entries
        $merged = DefaultsPreview::merge($stataResolved['envelope']['layers']);
        $this->assertSame("reghdfe\n", $merged['files']['.framework/packages/stata.txt']['content']);
        $this->assertArrayNotHasKey('packages', $merged);
        config(['framework.spec_parity' => true]);
        $stataResolved = (new Resolver($user))->resolve(['name' => 'Stata', 'language' => 'stata', 'package_sets' => [$stataSet->handle], 'settings' => ['project_ado' => true]]);
        $merged = DefaultsPreview::merge($stataResolved['envelope']['layers']);
        $this->assertSame(['source' => 'ssc', 'auto_attach' => false], $merged['packages']['default_packages']['reghdfe']);
        $this->assertTrue($merged['packages']['project_ado']);
        $this->assertArrayNotHasKey('.framework/packages/stata.txt', $merged['files'] ?? []);
        // An R project never takes a Stata set's packages
        $rResolved = (new Resolver($user))->resolve(['name' => 'R', 'language' => 'r', 'package_sets' => [$stataSet->handle]]);
        $this->assertArrayNotHasKey('reghdfe', DefaultsPreview::merge($rResolved['envelope']['layers'])['packages']['default_packages'] ?? []);
        $set = $this->pythonSet($user);
        $resolved = (new Resolver($user))->resolve(['name' => 'S', 'language' => 'r', 'package_sets' => [$set->handle]]);
        $this->assertNotContains($set->id, collect($resolved['pieces'])->pluck('facet_id'));
        $this->assertStringContainsString('Plots is for Python, so this R project leaves it out.', implode(' ', $resolved['notices']));
    }
}
