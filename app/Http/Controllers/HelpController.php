<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\HelpQuestion;
use App\Services\HelpAssistant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;

/** Help chat of the panel (see HelpAssistant). Every question has a cost in OpenAI: limited per user and day. */
class HelpController extends Controller
{
    public function ask(Request $request, HelpAssistant $assistant)
    {
        $validated = $request->validate([
            'question' => 'required|string|max:500',
            'screen' => 'nullable|string|max:40',
            'event_id' => 'nullable|integer',
            'history' => 'nullable|array|max:6',
            'history.*.role' => 'required|in:user,assistant',
            'history.*.content' => 'required|string|max:3000',
        ]);
        $user = Auth::user();

        if (!HelpAssistant::isEnabled()) {
            return response()->json(['message' => 'WeddingBot no está configurado: falta la clave de OpenAI en el servidor.'], 503);
        }
        $key = "help:{$user->id}:" . now()->toDateString();
        if (RateLimiter::tooManyAttempts($key, max(1, (int) config('services.openai.help_daily_limit', 50)))) {
            return response()->json(['message' => 'Llegaste al límite de consultas de hoy. Mañana podés seguir preguntando.'], 429);
        }

        $event = !empty($validated['event_id']) ? Event::find($validated['event_id']) : null;
        abort_if($event && !$user->canAccessEvent($event), 403, 'Acceso denegado: no tenés permisos sobre este evento.');

        $result = $assistant->ask($user, $validated['question'], $validated['history'] ?? [], $validated['screen'] ?? null, $event);
        if (!$result) {
            return response()->json(['message' => 'WeddingBot no pudo responder. Probá de nuevo en un momento.'], 503);
        }
        RateLimiter::hit($key, 86400);

        if ($result['kind'] === 'not_in_guide') {
            $role = HelpAssistant::roleOf($user);
            $screen = $validated['screen'] ?? null;
            HelpQuestion::record($role, isset(HelpAssistant::SCREENS[$screen]) ? $screen : null, HelpAssistant::withoutPersonalData($validated['question']));
        }

        return response()->json($result);
    }

    // What the guide is missing (admin)
    public function questions()
    {
        abort_unless(Auth::user()?->isAdmin(), 403, 'Solo el administrador puede ver las preguntas sin respuesta.');

        return response()->json(['questions' => HelpQuestion::orderByDesc('times')->orderByDesc('updated_at')->limit(100)->get()->map(fn ($q) => [
            'id' => $q->id,
            'question' => $q->question,
            'times' => $q->times,
            'role' => $q->role,
            'screen' => HelpAssistant::SCREENS[$q->screen] ?? null,
        ])]);
    }

    public function destroyQuestion($id)
    {
        abort_unless(Auth::user()?->isAdmin(), 403, 'Solo el administrador puede quitar preguntas.');
        HelpQuestion::findOrFail($id)->delete();

        return response()->json(['message' => 'Pregunta quitada.']);
    }
}
