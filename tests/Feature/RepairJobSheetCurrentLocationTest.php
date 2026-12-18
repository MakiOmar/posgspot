<?php

namespace Tests\Feature;

use App\BusinessLocation;
use App\Contact;
use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Schema;
use Modules\Repair\Entities\JobSheet;
use Modules\Repair\Entities\RepairStatus;
use Modules\Repair\Http\Controllers\DataController;
use Tests\TestCase;

/**
 * Staff/POS-only current device location on repair job sheets.
 */
class RepairJobSheetCurrentLocationTest extends TestCase
{
    use DatabaseTransactions;

    private const BUSINESS_ID = 1;

    protected function setUp(): void
    {
        parent::setUp();

        if (! class_exists(JobSheet::class) || ! Schema::hasTable('repair_job_sheets')) {
            $this->markTestSkipped('Repair job sheets table is not available.');
        }

        if (! Schema::hasColumn('repair_job_sheets', 'current_location_id')) {
            $this->markTestSkipped('current_location_id column is not migrated yet.');
        }
    }

    private function admin(): User
    {
        $user = User::where('business_id', self::BUSINESS_ID)
            ->where('allow_login', 1)
            ->whereNotNull('username')
            ->first();
        if (! $user) {
            $this->markTestSkipped('No login user for business 1.');
        }
        config(['constants.administrator_usernames' => $user->username]);

        return $user;
    }

    /**
     * @return array{0: BusinessLocation, 1: BusinessLocation|null, 2: Contact, 3: RepairStatus}
     */
    private function fixtures(): array
    {
        $locations = BusinessLocation::where('business_id', self::BUSINESS_ID)
            ->orderBy('id')
            ->take(2)
            ->get();
        if ($locations->isEmpty()) {
            $this->markTestSkipped('No business locations for business 1.');
        }

        $contact = Contact::where('business_id', self::BUSINESS_ID)
            ->where('type', 'customer')
            ->first();
        if (! $contact) {
            $this->markTestSkipped('No customer contact for business 1.');
        }

        $status = RepairStatus::where('business_id', self::BUSINESS_ID)->first();
        if (! $status) {
            $this->markTestSkipped('No repair status for business 1.');
        }

        return [$locations[0], $locations->get(1), $contact, $status];
    }

    public function test_job_sheet_tracks_current_location_separately_from_intake(): void
    {
        [$location, $secondLocation, $contact, $status] = $this->fixtures();
        $current = $secondLocation ?: $location;

        $jobSheet = JobSheet::create([
            'business_id' => self::BUSINESS_ID,
            'location_id' => $location->id,
            'current_location_id' => $current->id,
            'contact_id' => $contact->id,
            'job_sheet_no' => 'JS-LOC-'.uniqid(),
            'service_type' => 'carry_in',
            'serial_no' => 'SN-LOC-'.uniqid(),
            'status_id' => $status->id,
            'created_by' => $this->admin()->id,
        ]);

        $this->assertSame((int) $location->id, (int) $jobSheet->location_id);
        $this->assertSame((int) $current->id, (int) $jobSheet->current_location_id);
        $this->assertSame((int) $current->id, $jobSheet->effectiveCurrentLocationId());

        $jobSheet->current_location_id = null;
        $this->assertSame((int) $location->id, $jobSheet->effectiveCurrentLocationId());
    }

    public function test_pos_after_sale_saved_does_not_move_device_location(): void
    {
        [$location, $secondLocation, $contact, $status] = $this->fixtures();
        if (! $secondLocation) {
            $this->markTestSkipped('Need two business locations to move a device.');
        }

        $jobSheet = JobSheet::create([
            'business_id' => self::BUSINESS_ID,
            'location_id' => $location->id,
            'current_location_id' => $location->id,
            'contact_id' => $contact->id,
            'job_sheet_no' => 'JS-LOC-'.uniqid(),
            'service_type' => 'carry_in',
            'serial_no' => 'SN-LOC-'.uniqid(),
            'status_id' => $status->id,
            'created_by' => $this->admin()->id,
        ]);

        $existing = \App\Transaction::where('business_id', self::BUSINESS_ID)
            ->where('type', 'sell')
            ->orderByDesc('id')
            ->first();
        if (! $existing) {
            $this->markTestSkipped('No sell transaction to attach repair fields.');
        }

        $existing->repair_job_sheet_id = $jobSheet->id;
        $existing->repair_status_id = $status->id;

        $controller = new DataController();
        $controller->after_sale_saved([
            'transaction' => $existing,
            'input' => [
                'repair_job_sheet_id' => $jobSheet->id,
                'repair_status_id' => $status->id,
                'repair_current_location_id' => $secondLocation->id,
            ],
        ]);

        $jobSheet->refresh();
        // Location moves only via confirm-receive transfers — POS must not relocate the device.
        $this->assertSame((int) $location->id, (int) $jobSheet->current_location_id);
        $this->assertSame((int) $location->id, (int) $jobSheet->location_id);
    }

    public function test_storefront_lookup_does_not_expose_current_location(): void
    {
        [$location, $secondLocation, $contact, $status] = $this->fixtures();

        $jobSheet = JobSheet::create([
            'business_id' => self::BUSINESS_ID,
            'location_id' => $location->id,
            'current_location_id' => ($secondLocation ?: $location)->id,
            'contact_id' => $contact->id,
            'job_sheet_no' => 'JS-WEB-'.uniqid(),
            'service_type' => 'carry_in',
            'serial_no' => 'SN-WEB-'.uniqid(),
            'status_id' => $status->id,
            'created_by' => $this->admin()->id,
        ]);

        $response = $this->postJson('/api/storefront/v1/repair/status', [
            'search_type' => 'job_sheet_no',
            'search_number' => $jobSheet->job_sheet_no,
        ]);

        if (in_array($response->status(), [503, 404], true) && $response->json('success') === false) {
            // Module unavailable or not found path still must not leak location keys on success payloads.
            $this->assertArrayNotHasKey('current_location', $response->json('data') ?? []);
            $this->assertArrayNotHasKey('current_location_id', $response->json('data') ?? []);

            return;
        }

        $response->assertOk();
        $payload = $response->json('data');
        $this->assertIsArray($payload);
        $first = $payload[0] ?? $payload;
        $this->assertIsArray($first);
        $this->assertArrayNotHasKey('current_location', $first);
        $this->assertArrayNotHasKey('current_location_id', $first);
        $this->assertArrayNotHasKey('location_id', $first);
        $this->assertArrayNotHasKey('location', $first);
    }
}
