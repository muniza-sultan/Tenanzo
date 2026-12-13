<?php

use App\Models\Application;
use App\Models\Property;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

function applicationPayload(array $overrides = []): array
{
    return array_merge([
        'message'        => 'Quiet tenant, stable job.',
        'monthly_income' => 3500,
        'move_in_date'   => now()->addMonth()->toDateString(),
    ], $overrides);
}

test('a tenant can apply to several properties but only once to each', function () {
    $tenant = User::factory()->create(['role' => 'tenant']);
    [$first, $second] = Property::factory()->count(2)->create();

    $this->actingAs($tenant)->post("/properties/{$first->id}/apply", applicationPayload())
        ->assertRedirect('/my-applications');
    $this->actingAs($tenant)->post("/properties/{$second->id}/apply", applicationPayload())
        ->assertRedirect('/my-applications');

    $this->actingAs($tenant)->post("/properties/{$first->id}/apply", applicationPayload())
        ->assertStatus(409);

    expect(Application::where('tenant_id', $tenant->id)->count())->toBe(2);
});

test('a landlord cannot apply for a property', function () {
    $landlord = User::factory()->create(['role' => 'landlord']);
    $property = Property::factory()->create();

    $this->actingAs($landlord)->post("/properties/{$property->id}/apply", applicationPayload())
        ->assertForbidden();

    expect(Application::count())->toBe(0);
});

test('a guest is sent to login when applying', function () {
    $property = Property::factory()->create();

    $this->post("/properties/{$property->id}/apply", applicationPayload())
        ->assertRedirect('/login');
});

test('the move-in date must be in the future', function () {
    $tenant   = User::factory()->create(['role' => 'tenant']);
    $property = Property::factory()->create();

    $this->actingAs($tenant)
        ->post("/properties/{$property->id}/apply", applicationPayload([
            'move_in_date' => now()->subDay()->toDateString(),
        ]))
        ->assertSessionHasErrors('move_in_date');

    expect(Application::count())->toBe(0);
});

test('a landlord cannot decide on applications for another landlord\'s property', function () {
    $owner       = User::factory()->create(['role' => 'landlord']);
    $otherLord   = User::factory()->create(['role' => 'landlord']);
    $property    = Property::factory()->create(['user_id' => $owner->id]);
    $application = Application::factory()->create(['property_id' => $property->id]);

    $this->actingAs($otherLord)
        ->patch("/applications/{$application->id}/status", ['status' => 'approved'])
        ->assertForbidden();

    expect($application->fresh()->status)->toBe('pending');
});

test('only approved or rejected are valid decisions', function () {
    $landlord    = User::factory()->create(['role' => 'landlord']);
    $property    = Property::factory()->create(['user_id' => $landlord->id]);
    $application = Application::factory()->create(['property_id' => $property->id]);

    $this->actingAs($landlord)
        ->patch("/applications/{$application->id}/status", ['status' => 'pending'])
        ->assertSessionHasErrors('status');

    expect($application->fresh()->status)->toBe('pending');
});

test('rejecting an application stores the landlord note', function () {
    $landlord    = User::factory()->create(['role' => 'landlord']);
    $property    = Property::factory()->create(['user_id' => $landlord->id]);
    $application = Application::factory()->create(['property_id' => $property->id]);

    $this->actingAs($landlord)
        ->patch("/applications/{$application->id}/status", [
            'status'         => 'rejected',
            'landlord_notes' => 'Property already taken.',
        ])
        ->assertRedirect();

    expect($application->fresh())
        ->status->toBe('rejected')
        ->landlord_notes->toBe('Property already taken.');
});

test('a tenant only sees their own applications', function () {
    $tenant = User::factory()->create(['role' => 'tenant']);
    Application::factory()->count(2)->create(['tenant_id' => $tenant->id]);
    Application::factory()->count(3)->create();

    $this->actingAs($tenant)->get('/my-applications')
        ->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard/TenantView')
            ->has('applications', 2)
        );
});

test('the tenant dashboard poll picks up a new decision', function () {
    $tenant      = User::factory()->create(['role' => 'tenant']);
    $application = Application::factory()->create(['tenant_id' => $tenant->id]);

    $this->actingAs($tenant)->get('/my-applications')
        ->assertInertia(fn (Assert $page) => $page
            ->where('applications.0.status', 'pending')
            ->reloadOnly('applications', function (Assert $reload) use ($application) {
                $reload->where('applications.0.status', 'pending');
            })
        );

    $application->update(['status' => 'approved']);

    $this->actingAs($tenant)->get('/my-applications')
        ->assertInertia(fn (Assert $page) => $page
            ->reloadOnly('applications', fn (Assert $reload) => $reload
                ->where('applications.0.status', 'approved')
            )
        );
});
