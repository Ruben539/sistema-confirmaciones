<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Services\TimingParserService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TimingController extends Controller
{
    protected TimingParserService $parser;

    public function __construct(TimingParserService $parser)
    {
        $this->parser = $parser;
    }

    private function authorizeEvent(Event $event, bool $requireActive = false)
    {
        $user = Auth::user();
        if ($user && !$user->canAccessEvent($event)) {
            abort(403, 'Acceso denegado: No tenés permisos sobre este evento.');
        }
        if ($user && $user->role === 'planner') {

            if ($requireActive && !$event->isActive()) {
                abort(403, 'Acceso denegado: Este evento se encuentra inactivo, pausado o ya ha finalizado.');
            }
        }
    }

    /**
     * Obtener el timing guardado de un evento.
     */
    public function show($eventId)
    {
        $event = Event::with('planner')->findOrFail($eventId);
        $this->authorizeEvent($event);

        return response()->json([
            'timing' => $event->timing ?? [],
            'event' => [
                'id' => $event->id,
                'title' => $event->title,
                'couple_names' => $event->couple_names,
                'event_date' => $event->event_date,
                'location' => $event->location,
                'planner' => $event->planner,
            ]
        ]);
    }

    /**
     * Guardar o actualizar la lista de hitos del Timing.
     */
    public function save(Request $request, $eventId)
    {
        $event = Event::findOrFail($eventId);
        $this->authorizeEvent($event, true);

        $validated = $request->validate([
            'timing' => 'nullable|array',
            'timing.*.id' => 'nullable|string',
            'timing.*.time' => 'required|string|max:50',
            'timing.*.title' => 'required|string|max:255',
            'timing.*.description' => 'nullable|string',
            'timing.*.completed' => 'nullable|boolean',
        ]);

        $event->timing = $validated['timing'] ?? [];
        $event->save();

        return response()->json([
            'message' => '¡Timing del evento guardado con éxito!',
            'timing' => $event->timing,
        ]);
    }

    /**
     * Subir archivo (PDF, Word .docx, o .txt) o enviar texto pegado
     * para extraer y estructurar automáticamente el Timing.
     */
    public function upload(Request $request, $eventId)
    {
        $event = Event::findOrFail($eventId);
        $this->authorizeEvent($event, true);

        if ($request->hasFile('file')) {
            $request->validate([
                'file' => 'required|file|mimes:pdf,docx,doc,txt|max:12288', // Max 12MB
            ]);

            $file = $request->file('file');
            $ext = $file->getClientOriginalExtension();
            $path = $file->getRealPath();

            $result = $this->parser->parseFile($path, $ext);
        } elseif ($request->filled('text')) {
            $result = $this->parser->parseText($request->input('text'));
        } else {
            return response()->json([
                'message' => 'Por favor subí un archivo PDF o Word (.docx) o pegá el texto del cronograma.'
            ], 422);
        }

        if (empty($result['items'])) {
            return response()->json([
                'message' => 'No pudimos detectar horarios en el archivo. Verificá que tenga horas en formato "07:00", "16:30", etc.',
                'items' => [],
                'metadata' => $result['metadata'] ?? [],
            ], 422);
        }

        return response()->json([
            'message' => "Se detectaron {$result['count']} momentos en el cronograma con éxito.",
            'items' => $result['items'],
            'metadata' => $result['metadata'],
            'count' => $result['count'],
        ]);
    }

    /**
     * Marcar un hito como completado/pendiente en tiempo real durante el evento.
     */
    public function toggleItem(Request $request, $eventId, $itemId)
    {
        $event = Event::findOrFail($eventId);
        $this->authorizeEvent($event, true);

        $timing = $event->timing ?? [];
        $updated = false;

        foreach ($timing as &$item) {
            if (($item['id'] ?? '') === $itemId) {
                $item['completed'] = !($item['completed'] ?? false);
                $updated = true;
                break;
            }
        }
        unset($item);

        if ($updated) {
            $event->timing = $timing;
            $event->save();
        }

        return response()->json([
            'message' => 'Estado actualizado',
            'timing' => $event->timing,
        ]);
    }

    // ───────── One moment at a time (mobile app; hostesses can't get here, see EnforceRoleAccess) ─────────

    public function storeItem(Request $request, $eventId)
    {
        $item = ['id' => 'timing_' . Str::lower((string) Str::ulid())] + $this->validateItem($request) + ['completed' => false];

        return $this->changeItems($eventId, fn (array $items) => [$this->insertByTime($items, $item), $item], 'Momento agregado.', 201);
    }

    public function updateItem(Request $request, $eventId, $itemId)
    {
        $data = $this->validateItem($request);

        return $this->changeItems($eventId, function (array $items) use ($itemId, $data) {
            $index = $this->findItem($items, $itemId);
            $before = $items[$index];
            $item = array_merge($before, $data);
            if ($item['time'] === ($before['time'] ?? null)) {
                $items[$index] = $item; // same time: keeps its place (the planner may have ordered the list by hand)
                return [$items, $item];
            }
            array_splice($items, $index, 1);
            return [$this->insertByTime($items, $item), $item];
        }, 'Momento actualizado.');
    }

    public function destroyItem($eventId, $itemId)
    {
        return $this->changeItems($eventId, function (array $items) use ($itemId) {
            array_splice($items, $this->findItem($items, $itemId), 1);
            return [$items, null];
        }, 'Momento eliminado.');
    }

    private function validateItem(Request $request): array
    {
        $data = $request->validate([
            'time' => 'required|string|max:50',
            'title' => 'required|string|max:255',
            'description' => 'nullable|string|max:2000',
        ]);
        return ['time' => $data['time'], 'title' => $data['title'], 'description' => $data['description'] ?? ''];
    }

    // Reads, changes and saves the list with the event locked: two phones at once don't lose a change
    private function changeItems($eventId, callable $change, string $message, int $status = 200)
    {
        return DB::transaction(function () use ($eventId, $change, $message, $status) {
            $event = Event::lockForUpdate()->findOrFail($eventId);
            $this->authorizeEvent($event, true);

            // Old lists may have moments without id: the app calls them by their position
            $items = array_values($event->timing ?? []);
            foreach ($items as $i => $item) {
                $items[$i]['id'] = (string) (($item['id'] ?? '') ?: "timing_{$i}");
            }

            [$items, $item] = $change($items);
            $event->timing = array_values($items);
            $event->save();

            return response()->json(
                ['message' => $message] + ($item ? ['item' => $item] : []) + ['timing' => $event->timing],
                $status,
            );
        });
    }

    private function findItem(array $items, string $itemId): int
    {
        $index = array_search($itemId, array_column($items, 'id'), true);
        // Not 404: the app takes it as "the server doesn't have this function yet"
        abort_if($index === false, 410, 'Ese momento ya no existe: lo eliminaron desde otro dispositivo. Actualizá el cronograma.');
        return $index;
    }

    // Before the first moment that starts later; the rest of the list keeps its order
    private function insertByTime(array $items, array $item): array
    {
        $first = $this->startMinutes($items[0]['time'] ?? null);
        // 01:00 at the end of a party is after 23:00, unless the list itself starts before dawn
        $order = function (?string $time) use ($first) {
            $minutes = $this->startMinutes($time);
            return $minutes !== null && $minutes < 360 && $first !== null && $first >= 360 ? $minutes + 1440 : $minutes;
        };
        $new = $order($item['time']);
        $position = count($items);
        if ($new !== null) {
            foreach ($items as $i => $other) {
                if (($minutes = $order($other['time'] ?? null)) !== null && $minutes > $new) {
                    $position = $i;
                    break;
                }
            }
        }
        array_splice($items, $position, 0, [$item]);
        return $items;
    }

    // "20:30", "20:00 - 21:00 hs" → minutes of the start
    private function startMinutes(?string $time): ?int
    {
        return preg_match('/(\d{1,2}):(\d{2})/', (string) $time, $m) ? (int) $m[1] * 60 + (int) $m[2] : null;
    }
}
