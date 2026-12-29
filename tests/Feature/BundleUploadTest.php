<?php

use App\Models\Application;
use App\Models\Bundle;
use App\Models\Channel;
use App\Models\Device;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    Storage::fake('public');
    $this->application = Application::factory()->create();
    $this->production = Channel::factory()->for($this->application)->create(['name' => 'production']);
});

it('rotates at the limit and preserves pins, device bundles and each channel rollback', function () {
    Sanctum::actingAs($this->application->user);
    $staging = Channel::factory()->for($this->application)->create(['name' => 'staging']);
    $makeBundle = function (Channel $channel, array $attributes = []) {
        $bundle = Bundle::factory()->for($this->application)->for($channel)->create($attributes);
        Storage::disk('public')->put($bundle->file_path, 'test bundle');

        return $bundle;
    };

    // Equal timestamps verify that the retention and published channel order both break ties by ID.
    $this->freezeTime();
    $pinned = $makeBundle($this->production, ['is_pinned' => true]);
    $inUse = $makeBundle($this->production);
    Device::create(['device_identifier' => Str::uuid(), 'bundle_id' => $inUse->id]);
    $stagingRollback = $makeBundle($staging);
    $stagingCurrent = $makeBundle($staging);
    $oldProduction = $makeBundle($this->production);
    $currentProduction = $makeBundle($this->production);
    $this->application->update(['bundle_limit' => 6]);

    $response = $this->postJson(route('create-app-bundle'), [
        'application_id' => $this->application->uuid,
        'channel' => 'production',
        'name' => 'first upload at capacity',
        'file' => UploadedFile::fake()->create('bundle.zip'),
    ])->assertOk()->assertJsonPath('channel_id', $this->production->id);

    $newBundle = Bundle::findOrFail($response->json('id'));
    expect($this->application->bundles()->pluck('id')->all())->toEqualCanonicalizing([
        $pinned->id, $inUse->id, $stagingRollback->id, $stagingCurrent->id, $currentProduction->id, $newBundle->id,
    ]);
    Storage::disk('public')->assertMissing($oldProduction->file_path);
    Storage::disk('public')->assertExists([$newBundle->file_path, $currentProduction->file_path, $pinned->file_path, $inUse->file_path, $stagingCurrent->file_path, $stagingRollback->file_path]);
    $this->getJson(route('latest-app-bundle', ['application' => $this->application, 'channel' => 'production']))
        ->assertJsonPath('latest_bundle.id', $newBundle->id);
});

it('accepts uploads when retention is unlimited or the protected bundles exceed the target', function (?int $limit) {
    Sanctum::actingAs($this->application->user);
    $old = Bundle::factory()->for($this->application)->for($this->production)->create();
    $this->application->update(['bundle_limit' => $limit]);

    $this->postJson(route('create-app-bundle'), [
        'application_id' => $this->application->id,
        'channel' => 'production',
        'file' => UploadedFile::fake()->create('bundle.zip'),
    ])->assertOk();

    expect($this->application->bundles()->count())->toBe(2);
    $this->assertModelExists($old);
})->with(['unlimited' => [null], 'protect the rollback' => [1]]);

it('rejects unauthorized uploads and foreign channels before storing an archive', function () {
    $otherApp = Application::factory()->create();
    Channel::factory()->for($otherApp)->create(['name' => 'foreign']);
    $data = ['application_id' => $this->application->uuid, 'file' => UploadedFile::fake()->create('bundle.zip')];

    Sanctum::actingAs($otherApp->user);
    $this->postJson(route('create-app-bundle'), $data)->assertForbidden();

    Sanctum::actingAs($this->application->user);
    $this->postJson(route('create-app-bundle'), $data + ['channel' => 'foreign'])
        ->assertUnprocessable()->assertJsonValidationErrors('channel');

    expect(Storage::disk('public')->allFiles())->toBeEmpty();
    expect($this->application->bundles()->count())->toBe(0);
});

it('rolls back retention and removes the failed upload before a successful retry', function () {
    Sanctum::actingAs($this->application->user);
    $this->application->update(['bundle_limit' => 1]);
    $old = Bundle::factory()->for($this->application)->create(['channel_id' => null]);
    Storage::disk('public')->put($old->file_path, 'test bundle');

    $shouldFail = true;
    Bundle::created(function () use (&$shouldFail) {
        if ($shouldFail) {
            throw new RuntimeException('Simulated transaction failure after retention');
        }
    });

    $data = ['application_id' => $this->application->uuid, 'file' => UploadedFile::fake()->create('bundle.zip')];
    $this->postJson(route('create-app-bundle'), $data)->assertServerError();

    $this->assertModelExists($old);
    expect(Storage::disk('public')->allFiles())->toBe([$old->file_path]);

    $shouldFail = false;
    $response = $this->postJson(route('create-app-bundle'), $data)->assertOk();
    $this->assertModelMissing($old);
    expect(Storage::disk('public')->allFiles())->toBe([$response->json('file_path')]);
});
