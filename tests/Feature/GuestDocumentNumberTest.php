<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Guest;
use App\Models\User;
use App\Services\GuestCheckIn;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GuestDocumentNumberTest extends TestCase
{
    use RefreshDatabase;

    private function makePlannerAndEvent(): array
    {
        $planner = User::factory()->create(['role' => 'planner']);

        $event = Event::create([
            'user_id' => $planner->id,
            'title' => 'Boda Prueba',
            'couple_names' => 'Ana & Luis',
            'event_type' => 'boda',
            'event_date' => now()->addMonth()->toDateString(),
            'location' => 'Salón Real',
            'max_guests' => 100,
            'status' => 'active',
            'is_enabled' => true,
        ]);

        return [$planner, $event];
    }

    public function test_can_create_and_update_document_number_for_guest_and_companions(): void
    {
        [$planner, $event] = $this->makePlannerAndEvent();

        $createRes = $this->actingAs($planner)->postJson("/api/events/{$event->id}/guests", [
            'name' => 'Ruben Flores',
            'phone' => '0972495723',
            'document_number' => '4.567.890',
            'adults' => 2,
            'youth' => 0,
            'children' => 1,
            'members' => [
                ['name' => 'Laura Gómez', 'document_number' => '3.210.987', 'category' => 'adult'],
                ['name' => 'Sofía Flores', 'document_number' => '7.654.321', 'category' => 'child'],
            ],
        ]);

        $createRes->assertStatus(201);
        $guestId = $createRes->json('guest.id');
        $guest = Guest::with('members')->findOrFail($guestId);

        $this->assertSame('4.567.890', $guest->document_number);
        $this->assertCount(2, $guest->members);
        $this->assertSame('3.210.987', $guest->members[0]->document_number);
        $this->assertSame('7.654.321', $guest->members[1]->document_number);

        // Update titular cédula
        $updateRes = $this->actingAs($planner)->putJson("/api/guests/{$guest->id}", [
            'document_number' => '4567891',
        ]);
        $updateRes->assertOk();
        $this->assertSame('4567891', $guest->fresh()->document_number);

        // Update companions' cédulas
        $membersRes = $this->actingAs($planner)->putJson("/api/guests/{$guest->id}/members", [
            'members' => [
                ['id' => $guest->members[0]->id, 'name' => 'Laura Gómez', 'document_number' => '3.999.000', 'category' => 'adult'],
                ['id' => $guest->members[1]->id, 'name' => 'Sofía Flores', 'document_number' => '', 'category' => 'child'],
            ],
        ]);
        $membersRes->assertOk();
        $guest->refresh()->load('members');
        $this->assertSame('3.999.000', $guest->members[0]->document_number);
        $this->assertNull($guest->members[1]->document_number);

        // Door check-in people list exposes cédulas
        $people = GuestCheckIn::people($guest);
        $this->assertSame('4567891', $people[0]['document_number']);
        $this->assertSame('3.999.000', $people[1]['document_number']);
        $this->assertNull($people[2]['document_number']);
    }

    public function test_excel_import_saves_document_number_for_guest_and_companions(): void
    {
        [$planner, $event] = $this->makePlannerAndEvent();

        $res = $this->actingAs($planner)->postJson("/api/events/{$event->id}/guests/import", [
            'guests' => [
                [
                    'name' => 'Carlos Ruiz',
                    'phone' => '0981112233',
                    'document_number' => '1.234.567',
                    'companion_adults' => 1,
                    'companion_children' => 0,
                    'companions' => 'María Ruiz',
                    'members' => [
                        ['name' => 'María Ruiz', 'document_number' => '2.345.678', 'category' => 'adult'],
                    ],
                ],
            ],
        ]);

        $res->assertOk();
        $guest = Guest::with('members')->where('event_id', $event->id)->firstOrFail();
        $this->assertSame('1.234.567', $guest->document_number);
        $this->assertCount(1, $guest->members);
        $this->assertSame('2.345.678', $guest->members[0]->document_number);
    }
}
