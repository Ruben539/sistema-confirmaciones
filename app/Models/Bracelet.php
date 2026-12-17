<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Access bracelet of an event. It is printed blank (and linked to a person at the door) or personalized
 * (already linked to a person of a confirmed invitation, with their name on it).
 *
 * The QR holds a random code with the PREFIX, so a scanner can tell a bracelet from a guest's pass.
 * Only its SHA-256 hash is searchable; the encrypted value is kept to reprint it.
 */
class Bracelet extends Model
{
    public const PREFIX = 'PUL-';

    public const STATUS_AVAILABLE = 'available';
    public const STATUS_ASSIGNED = 'assigned';
    public const STATUS_REVOKED = 'revoked';

    public const KIND_BLANK = 'blank';
    public const KIND_PERSONALIZED = 'personalized';

    // Event modes (events.bracelet_mode)
    public const MODE_NONE = 'none';
    public const MODE_ACCESS = 'access';
    public const MODES = [self::MODE_NONE, self::MODE_ACCESS];

    protected $fillable = ['batch', 'kind'];

    protected $hidden = ['code_hash', 'code_encrypted'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_holder' => 'boolean',
            'code_encrypted' => 'encrypted',
            'assigned_at' => 'datetime',
            'checked_in_at' => 'datetime',
            'last_scan_at' => 'datetime',
            'revoked_at' => 'datetime',
            'scan_count' => 'integer',
        ];
    }

    /**
     * Creates an available bracelet for the event and returns it with the code to print.
     *
     * @return array{0: Bracelet, 1: string}
     */
    public static function generate(Event $event, ?string $batch, string $kind = self::KIND_BLANK): array
    {
        $code = self::PREFIX . self::randomCode();

        $bracelet = new self(['batch' => $batch, 'kind' => $kind]);
        $bracelet->forceFill([
            'event_id' => $event->id,
            'code_hash' => self::hashOf($code),
            'code_encrypted' => $code,
            'last4' => substr($code, -4),
            'status' => self::STATUS_AVAILABLE,
        ])->save();

        return [$bracelet, $code];
    }

    /**
     * 28 characters without look-alikes (no 0/O, 1/I/L), only upper case: survives scanners that change
     * the case and can be typed by hand when a QR doesn't read (~138 bits of randomness).
     */
    private static function randomCode(): string
    {
        $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
        $code = '';
        for ($i = 0; $i < 28; $i++) {
            $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $code;
    }

    public static function hashOf(string $code): string
    {
        return hash('sha256', $code);
    }

    /**
     * True when a scanned text is a bracelet code (and not a guest's pass).
     */
    public static function looksLikeCode(string $text): bool
    {
        return str_starts_with(strtoupper(trim($text)), self::PREFIX);
    }

    /**
     * Finds a bracelet by the scanned (or typed) text, ignoring case and spaces.
     */
    public static function findByCode(string $text): ?self
    {
        $code = strtoupper(preg_replace('/\s+/', '', $text));
        if (!self::looksLikeCode($code)) {
            return null;
        }

        return self::where('code_hash', self::hashOf($code))->first();
    }

    public function isAvailable(): bool
    {
        return $this->status === self::STATUS_AVAILABLE;
    }

    public function isAssigned(): bool
    {
        return $this->status === self::STATUS_ASSIGNED;
    }

    public function isRevoked(): bool
    {
        return $this->status === self::STATUS_REVOKED;
    }

    /**
     * The person inside the invitation: 'holder', the companion's id, or 'unnamed'.
     */
    public function personKind(): string
    {
        if ($this->is_holder) {
            return 'holder';
        }

        return $this->guest_member_id !== null ? (string) $this->guest_member_id : 'unnamed';
    }

    /**
     * Links the bracelet to a person of an invitation (holder, named companion or unnamed companion).
     */
    public function assignTo(Guest $guest, ?GuestMember $member, bool $isHolder, string $personName): void
    {
        $this->forceFill([
            'guest_id' => $guest->id,
            'guest_member_id' => $member?->id,
            'is_holder' => $isHolder,
            'person_name' => mb_substr($personName, 0, 120),
            'status' => self::STATUS_ASSIGNED,
            'assigned_at' => now(),
            'checked_in_at' => null,
        ])->save();
    }

    /**
     * Back to stock (linked to the wrong person). The person's check-in is not undone.
     */
    public function unlink(): void
    {
        $this->forceFill([
            'guest_id' => null,
            'guest_member_id' => null,
            'is_holder' => false,
            'person_name' => null,
            'status' => self::STATUS_AVAILABLE,
            'assigned_at' => null,
            'checked_in_at' => null,
            'kind' => self::KIND_BLANK,
        ])->save();
    }

    /**
     * Never valid again (lost, broken or handed to the wrong person).
     */
    public function revoke(string $reason, ?User $user): void
    {
        $this->forceFill([
            'status' => self::STATUS_REVOKED,
            'revoked_at' => now(),
            'revoked_reason' => mb_substr($reason, 0, 120),
            'revoked_by' => $user?->id,
        ])->save();
    }

    /**
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /**
     * @return BelongsTo<Guest, $this>
     */
    public function guest(): BelongsTo
    {
        return $this->belongsTo(Guest::class);
    }

    /**
     * @return BelongsTo<GuestMember, $this>
     */
    public function member(): BelongsTo
    {
        return $this->belongsTo(GuestMember::class, 'guest_member_id');
    }
}
