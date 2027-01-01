<?php

use Illuminate\Support\Facades\Schema;

/**
 * A bookmark or an old tab lands on a detail page of an install whose
 * migrations never ran: the setup screen, as on the listing, not a 500.
 */
it('shows the setup screen on a detail page while the tables are missing', function (string $route) {
    $this->actingAs($this->superUser());

    config()->set('database.connections.unmigrated', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    $default = config('database.default');
    config()->set('database.default', 'unmigrated');
    Schema::clearResolvedInstances();

    try {
        $this->get(cp_route($route, 1))->assertOk()->assertSee('affiliates::Listing', false);
    } finally {
        config()->set('database.default', $default);
        Schema::clearResolvedInstances();
    }
})->with([
    'affiliates.partners.show',
    'affiliates.partners.edit',
    'affiliates.rates.edit',
    'affiliates.jv.edit',
    'affiliates.partners.create',
    'affiliates.rates.create',
    'affiliates.jv.create',
]);
