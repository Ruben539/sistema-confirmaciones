<?php

namespace App\Services;

use App\Http\Controllers\CasitaController;
use App\Http\Controllers\ContractController;
use App\Http\Controllers\GuestController;
use App\Http\Controllers\TableController;
use App\Models\Bracelet;
use App\Models\CasitaEvent;
use App\Models\Event;
use App\Models\EventDedication;
use App\Models\EventSongRequest;
use App\Models\EventTriviaResponse;
use App\Models\Guest;
use App\Models\PlanRequest;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * Read-only figures of the help chat. OpenAI only picks which ones from this closed list (see HelpAssistant): the
 * numbers and the text are written here and never sent to it. They come from the same code as the screens, so both
 * always say the same.
 */
class HelpData
{
    private const ALL = ['admin', 'planner', 'hostess'];
    private const TEAM = ['admin', 'planner'];

    // key => [what it answers (OpenAI reads it), roles, needs the active event, screen]
    public const QUERIES = [
        'guest_status' => ['invitaciones del evento: total, confirmadas, pendientes de responder y rechazadas', self::ALL, true, 'guests'],
        'people' => ['personas (no invitaciones) invitadas y confirmadas: adultos, jóvenes, niños', self::ALL, true, 'guests'],
        'sending' => ['invitaciones enviadas y sin enviar, quiénes la recibieron y no respondieron, y avance de los envíos en curso', self::TEAM, true, 'guests'],
        'missing_data' => ['invitados sin cédula, sin teléfono o a los que falta avisarles un cambio de cantidad', self::TEAM, true, 'guests'],
        'dietary' => ['restricciones alimentarias: cuántas y cuáles', self::ALL, true, 'guests'],
        'tables' => ['mesas: cantidad, asientos, personas sin mesa y mesas con lugar libre', self::TEAM, true, 'tables'],
        'checkin' => ['ingresos en la puerta: cuántos entraron y cuántos faltan llegar', self::ALL, true, 'guests'],
        'bracelets' => ['pulseras: cuántas hay, entregadas y sin entregar', self::ALL, true, 'bracelets'],
        'messages' => ['mensajes de invitados: cuántos esperan respuesta y cuántos sin leer', self::TEAM, true, 'messages'],
        'event_info' => ['fecha y lugar del evento, días que faltan y fecha límite para confirmar', self::ALL, true, null],
        'quota' => ['plan del evento y cupo de invitados usado y libre', self::TEAM, true, null],
        'party' => ['canciones pedidas, dedicatorias y jugadores de la trivia', self::TEAM, true, 'invitation'],
        'my_events' => ['lista y cantidad de eventos de confirmaciones a los que tiene acceso (próximos y finalizados)', self::ALL, false, null],
        'pending_admin' => ['pedidos de plan sin responder y eventos sin contrato firmado', ['admin'], false, 'planners'],
        'casita_summary' => ['Casita: cantidad de eventos, facturado, cobrado, saldo, promedio, menús y servicios más vendidos, según la fecha del evento (usa el período)', ['admin'], false, 'casita_dashboard'],
        'casita_income' => ['Casita: plata que entró, garantías, señas y devoluciones, según la fecha del pago (usa el período)', ['admin'], false, 'casita_payments'],
        'casita_events' => ['Casita: lista de eventos con cliente, fecha y saldo (usa el período; sin período, los próximos)', ['admin'], false, 'casita_events'],
        'casita_debts' => ['Casita: eventos ya realizados con saldo sin cobrar, y próximos sin garantía', ['admin'], false, 'casita_dashboard'],
    ];

    private const MAX_LINES = 10;

    /** What a role can ask: [key => description] */
    public static function forRole(string $role): array
    {
        return array_map(fn ($q) => $q[0], array_filter(self::QUERIES, fn ($q) => in_array($role, $q[1], true)));
    }

    /**
     * @param string[] $keys
     * @return array{text: string, screen: ?string}|null null = none of them is for this user
     */
    public function answer(User $user, array $keys, ?Event $event, ?string $from = null, ?string $to = null): ?array
    {
        $keys = array_slice(array_values(array_unique(array_intersect($keys, array_keys(self::forRole(HelpAssistant::roleOf($user)))))), 0, 3);
        if (!$keys) {
            return null;
        }
        $event = $event && $user->canAccessEvent($event) ? $event : null;
        $blocks = [];
        $named = false;
        foreach ($keys as $key) {
            if (!self::QUERIES[$key][2]) {
                $blocks[] = str_starts_with($key, 'casita_') ? $this->{$key}($user, $from, $to) : $this->{$key}($user);
                continue;
            }
            if (!$event) {
                $blocks['no_event'] = 'Para darte ese dato, elegí primero un evento en **Evento Activo**, arriba del menú.';
                continue;
            }
            // Which event the figures are of
            $blocks[] = ($named ? '' : '**' . ($event->couple_names ?: $event->title) . "**\n") . $this->{$key}($event);
            $named = true;
        }

        return ['text' => implode("\n\n", $blocks), 'screen' => self::QUERIES[$keys[0]][3]];
    }

    // ───────── Text ─────────

    private static function n($number): string
    {
        return number_format((float) $number, 0, ',', '.');
    }

    private static function gs($amount): string
    {
        return '₲ ' . self::n($amount);
    }

    private static function count($number, string $one, string $many): string
    {
        return '**' . self::n($number) . '** ' . ((int) $number === 1 ? $one : $many);
    }

    private static function date($date): string
    {
        return $date ? Carbon::parse($date)->format('d/m/Y') : 'sin fecha';
    }

    /** "- " lines, up to MAX_LINES */
    private static function lines(iterable $lines, ?int $total = null): string
    {
        $lines = collect($lines)->values();
        $left = ($total ?? $lines->count()) - min($lines->count(), self::MAX_LINES);

        return $lines->take(self::MAX_LINES)->map(fn ($l) => "\n- {$l}")->implode('') . ($left > 0 ? "\n- … y {$left} más" : '');
    }

    private static function daysTo($date): string
    {
        $days = (int) Carbon::today()->diffInDays(Carbon::parse($date)->startOfDay(), false);

        return match (true) {
            $days === 0 => 'es hoy',
            $days === 1 => 'falta 1 día',
            $days > 1 => "faltan {$days} días",
            default => 'ya pasó',
        };
    }

    // ───────── Active event ─────────

    private function guestStats(Event $event): array
    {
        return app(GuestController::class)->index($event->id)->getData(true)['stats'];
    }

    private function guest_status(Event $event): string
    {
        $s = $this->guestStats($event);

        return 'Confirmaron ' . '**' . self::n($s['confirmed_guests']) . ' de ' . self::n($s['total_guests']) . '** invitaciones (' . self::n($s['confirmed_passes']) . ' personas).'
            . self::lines([
                self::count($s['pending_guests'], 'pendiente de responder', 'pendientes de responder'),
                self::count($s['declined_guests'], 'rechazada', 'rechazadas'),
            ]);
    }

    private function people(Event $event): string
    {
        $s = $this->guestStats($event);
        $detail = fn ($k) => self::n($s["{$k}_adults"]) . ' adultos, ' . self::n($s["{$k}_youth"]) . ' jóvenes y ' . self::n($s["{$k}_children"]) . ' niños';

        return 'Hay ' . self::count($s['confirmed_passes'], 'persona confirmada', 'personas confirmadas') . ': ' . $detail('confirmed') . '.'
            . self::lines([
                'Invitadas en total: **' . self::n($s['total_passes']) . '** (' . $detail('total') . ')',
                'En invitaciones sin responder: **' . self::n($s['pending_passes']) . '**',
            ]);
    }

    private function sending(Event $event): string
    {
        $guests = Guest::where('event_id', $event->id)->get(['id', 'status', 'whatsapp_status', 'phone']);
        $sent = $guests->where('whatsapp_status', 'sent');
        $left = $guests->where('whatsapp_status', '!=', 'sent');
        $kinds = ['invitation' => 'Invitaciones', 'reminder' => 'Recordatorios', 'location' => 'Ubicación corregida', 'corrections' => 'Correcciones de cantidad'];
        $sends = collect(SendProgress::forEvent($event->id)['sends'])->where('active', true)->map(fn ($s) => "{$kinds[$s['mode']]}, envío en curso: **{$s['percent']}%** ({$s['sent']} de {$s['total']} enviados"
            . ($s['failed'] ? ", {$s['failed']} con error" : '') . ')' . ($s['worker_down'] ? '. ⚠️ El procesador de envíos no está funcionando' : ($s['waiting'] ? ". {$s['waiting']}" : '')));

        return ($left->isEmpty() ? 'No quedan invitaciones sin enviar.' : 'Hay ' . self::count($left->count(), 'invitación sin enviar', 'invitaciones sin enviar') . '.')
            . self::lines([
                self::count($sent->count(), 'enviada', 'enviadas'),
                self::count($sent->where('status', 'pending')->count(), 'la recibió y todavía no respondió', 'la recibieron y todavía no respondieron'),
                ...$sends,
            ]);
    }

    // Same rules as the "datos" filter of the list (resources/js/guestFilters.js)
    private function missing_data(Event $event): string
    {
        $guests = Guest::where('event_id', $event->id)->get(['id', 'status', 'phone', 'document_number', 'pending_correction_from']);

        return 'Datos que faltan en la lista:' . self::lines([
            self::count($guests->filter(fn ($g) => trim((string) $g->document_number) === '')->count(), 'invitado sin cédula', 'invitados sin cédula'),
            self::count($guests->filter(fn ($g) => !preg_match('/\d/', (string) $g->phone))->count(), 'invitado sin teléfono', 'invitados sin teléfono'),
            self::count($guests->filter(fn ($g) => $g->pending_correction_from !== null && $g->status !== 'declined')->count(), 'con la cantidad cambiada y sin avisar', 'con la cantidad cambiada y sin avisar'),
        ]);
    }

    private function dietary(Event $event): string
    {
        $summary = $this->guestStats($event)['dietary_summary'];
        if (!$summary['total']) {
            return 'Ningún invitado tiene cargada una restricción alimentaria.';
        }
        $kinds = collect($summary['list'])->groupBy(fn ($g) => mb_strtolower(trim($g['dietary_restrictions'])))->sortByDesc(fn ($list) => $list->count());

        return 'Hay ' . self::count($summary['total'], 'invitación con restricción alimentaria', 'invitaciones con restricción alimentaria') . ':'
            . self::lines($kinds->map(fn ($list) => trim($list->first()['dietary_restrictions']) . ': **' . $list->count() . '**'));
    }

    private function tables(Event $event): string
    {
        $data = app(TableController::class)->index($event->id)->getData(true);
        $s = $data['stats'];
        if (!$s['total_tables']) {
            return 'Todavía no hay mesas creadas. Personas sin mesa: **' . self::n($s['unassigned_passes']) . '**.';
        }
        $free = collect($data['tables'])->map(fn ($t) => ['name' => $t['name'], 'free' => (int) $t['capacity'] - (int) $t['occupied_passes']])
            ->filter(fn ($t) => $t['free'] > 0)->sortByDesc('free');

        return 'Hay ' . self::count($s['unassigned_passes'], 'persona sin mesa', 'personas sin mesa') . ' (sin contar a los que rechazaron).'
            . "\nSon " . self::count($s['total_tables'], 'mesa', 'mesas') . ' con ' . self::n($s['total_capacity']) . ' asientos; ' . self::n($s['assigned_passes']) . ' están ocupados.'
            . ($free->isEmpty() ? "\nNo quedan mesas con lugar." : "\nMesas con lugar:" . self::lines($free->map(fn ($t) => "{$t['name']}: **{$t['free']}** " . ($t['free'] === 1 ? 'libre' : 'libres'))));
    }

    private function checkin(Event $event): string
    {
        $s = $this->guestStats($event);

        return 'Ingresaron ' . self::count($s['attended_passes'], 'persona', 'personas') . ' de ' . self::n($s['confirmed_passes']) . ' confirmadas.'
            . self::lines(array_filter([
                'Invitaciones que ya entraron: **' . self::n($s['attended_guests']) . '**',
                'Invitaciones que faltan llegar: **' . self::n($s['pending_arrival']) . '**',
                $s['partial_groups'] ? 'Grupos que entraron incompletos: **' . self::n($s['partial_groups']) . '**' : null,
            ]));
    }

    private function bracelets(Event $event): string
    {
        if (!$event->usesBracelets()) {
            return 'Este evento no usa pulseras.';
        }
        $by = Bracelet::where('event_id', $event->id)->selectRaw('status, COUNT(*) AS total')->groupBy('status')->toBase()->pluck('total', 'status');

        return 'Hay ' . self::count($by->sum(), 'pulsera', 'pulseras') . ':' . self::lines([
            'Asignadas a una persona: **' . self::n($by[Bracelet::STATUS_ASSIGNED] ?? 0) . '**',
            'Disponibles: **' . self::n($by[Bracelet::STATUS_AVAILABLE] ?? 0) . '**',
            'Anuladas: **' . self::n($by[Bracelet::STATUS_REVOKED] ?? 0) . '**',
        ]);
    }

    private function messages(Event $event): string
    {
        $chats = Guest::where('event_id', $event->id)->whereNotNull('last_message_at')->get(['id', 'unread_messages', 'needs_reply']);
        $waiting = $chats->where('needs_reply', true)->count();

        return ($waiting ? self::count($waiting, 'invitado espera', 'invitados esperan') . ' una respuesta.' : 'Nadie espera una respuesta.')
            . "\nMensajes sin leer: **" . self::n($chats->sum('unread_messages')) . '**.';
    }

    private function event_info(Event $event): string
    {
        $deadline = $event->rsvpDeadline();

        return 'Datos del evento:' . self::lines([
            'Fecha: ' . ($event->event_date ? '**' . self::date($event->event_date) . '** (' . self::daysTo($event->event_date) . ')' : 'sin cargar'),
            'Lugar: ' . ($event->location ?: 'sin cargar'),
            'Límite para confirmar: ' . ($deadline ? '**' . self::date($deadline) . '** (' . self::daysTo($deadline) . ')' : 'sin cargar'),
            ...($event->isActive() ? [] : ['El evento está finalizado o inactivo: solo lectura']),
        ]);
    }

    private function quota(Event $event): string
    {
        $used = Guest::where('event_id', $event->id)->count();
        $free = max(0, (int) $event->max_guests - $used);

        return ($free ? 'Quedan ' . self::count($free, 'lugar libre', 'lugares libres') : 'No quedan lugares libres')
            . ' en el cupo: ' . self::n($used) . ' de ' . self::n($event->max_guests) . ' invitaciones usadas.'
            . "\nPlan: " . Event::planLabel($event->plan_type, (int) $event->max_guests) . '.';
    }

    private function party(Event $event): string
    {
        $dedications = EventDedication::where('event_id', $event->id);

        return 'Actividad de la fiesta:' . self::lines([
            'Canciones pedidas: **' . self::n(EventSongRequest::where('event_id', $event->id)->count()) . '**',
            'Dedicatorias: **' . self::n((clone $dedications)->count()) . '** (' . self::n((clone $dedications)->where('is_approved', false)->count()) . ' sin aprobar)',
            'Partidas de trivia: **' . self::n(EventTriviaResponse::where('event_id', $event->id)->count()) . '**',
        ]);
    }

    // ───────── Without an event ─────────

    private function my_events(User $user): string
    {
        $events = match (true) {
            $user->isAdmin() => Event::query(),
            $user->isPlanner() => Event::where('user_id', $user->id),
            default => $user->hostessEvents(),
        };
        $events = $events->orderBy('event_date')->get();
        [$active, $finished] = $events->partition(fn (Event $e) => $e->isActive());

        return self::count($active->count(), 'evento activo', 'eventos activos') . ' y ' . self::n($finished->count()) . ' finalizados o inactivos.'
            . self::lines($active->map(fn ($e) => ($e->couple_names ?: $e->title) . ': ' . ($e->event_date ? self::date($e->event_date) . ' (' . self::daysTo($e->event_date) . ')' : 'sin fecha')));
    }

    private function pending_admin(): string
    {
        [$casita, $events] = collect(ContractController::missingContracts())->partition(fn ($e) => $e instanceof CasitaEvent);

        return 'Pendientes de administración:' . self::lines([
            'Pedidos de plan o Invitación Digital sin responder: **' . self::n(PlanRequest::where('status', 'pending')->count()) . '**',
            'Eventos de confirmaciones sin contrato firmado: **' . self::n($events->count()) . '**',
            'Eventos de Casita sin contrato firmado: **' . self::n($casita->count()) . '**',
        ]);
    }

    // ───────── Casita (admin) ─────────

    private function casita(User $user, string $action, array $query): array
    {
        $request = Request::create('/', 'GET', array_filter($query));
        $request->setUserResolver(fn () => $user);

        return app(CasitaController::class)->{$action}($request)->getData(true);
    }

    private static function period(?string $from, ?string $to): string
    {
        return match (true) {
            $from && $to => 'del ' . self::date($from) . ' al ' . self::date($to),
            (bool) $from => 'desde el ' . self::date($from),
            (bool) $to => 'hasta el ' . self::date($to),
            default => 'todos los años',
        };
    }

    private function casita_summary(User $user, ?string $from, ?string $to): string
    {
        $data = $this->casita($user, 'summary', compact('from', 'to'));
        $t = $data['totals'];
        $top = fn ($list) => collect($list)->take(3)->map(fn ($i) => "{$i['name']} ({$i['events']})")->implode(', ');

        return '**Casita**, ' . self::period($from, $to) . ' (por fecha del evento): ' . self::count($t['events'], 'evento', 'eventos') . '.'
            . (!$t['events'] ? '' : self::lines(array_filter([
                'Facturado: **' . self::gs($t['budget_total']) . '**',
                'Cobrado: **' . self::gs($t['paid_total']) . '**',
                'Saldo pendiente: **' . self::gs($t['balance']) . '**',
                'Promedio por evento: ' . self::gs($t['avg_ticket']),
                'Menús más vendidos: ' . $top($data['menus']),
                $data['services'] ? 'Servicios más vendidos: ' . $top($data['services']) : null,
            ])));
    }

    private function casita_income(User $user, ?string $from, ?string $to): string
    {
        $by = collect($this->casita($user, 'payments', compact('from', 'to')))->groupBy('kind')->map(fn ($list) => $list->sum('amount'));
        $refunded = (int) ($by['devolucion'] ?? 0);

        return '**Casita**, ' . self::period($from, $to) . ' (por fecha del pago): entraron **' . self::gs($by->except('devolucion')->sum()) . '**.'
            . self::lines([
                'De eso, garantías: ' . self::gs($by['garantia'] ?? 0) . ' y señas: ' . self::gs($by['sena'] ?? 0),
                'Devoluciones: ' . self::gs($refunded),
            ]);
    }

    private function casita_events(User $user, ?string $from, ?string $to): string
    {
        $period = $from || $to;
        $events = $this->casita($user, 'index', compact('from', 'to') + ['sort' => 'date_asc', 'when' => $period ? null : 'upcoming'])['events'];
        $label = $period ? self::period($from, $to) : 'próximos';

        return "**Casita**, {$label}: " . self::count(count($events), 'evento', 'eventos') . '.'
            . self::lines(array_map(fn ($e) => self::date($e['event_date']) . " · {$e['client_name']} · " . ($e['balance'] > 0 ? 'saldo ' . self::gs($e['balance']) : 'pagado'), $events));
    }

    private function casita_debts(User $user, ?string $from, ?string $to): string
    {
        $data = $this->casita($user, 'summary', []);
        $overdue = $data['overdue_stats'];
        $upcoming = $data['upcoming_stats'];

        return '**Casita**: ' . self::count($overdue['count'], 'evento ya realizado', 'eventos ya realizados') . ' con saldo sin cobrar, por **' . self::gs($overdue['balance']) . '**.'
            . self::lines(array_map(fn ($e) => self::date($e['event_date']) . " · {$e['client_name']} · " . self::gs($e['balance']), $data['overdue']), $overdue['count'])
            . "\nPróximos eventos: " . self::gs($upcoming['balance']) . ' por cobrar. En los próximos 30 días, sin garantía: **' . self::n($upcoming['without_guarantee']) . '**.';
    }
}
