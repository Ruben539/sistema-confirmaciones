<?php

namespace App\Services;

use App\Models\Event;
use App\Models\Guest;

/**
 * Every WhatsApp text a guest receives from the bot, in one voice: warm, personal and on behalf of the
 * hosts (never "the system", "registered", "rejected"...). Some answers have several versions picked at
 * random so the conversation doesn't feel like a machine repeating itself.
 * WhatsApp formatting: *bold* uses ONE asterisk.
 */
class GuestMessages
{
    public static function hosts(?Event $event): string
    {
        return $event ? ($event->couple_names ?: $event->title) : 'los anfitriones';
    }

    // "Lorena y Claudio" -> plural verbs; "Candela" -> singular
    public static function isPlural(string $hosts): bool
    {
        return (bool) preg_match('/\s(y|e)\s|&|,/iu', $hosts);
    }

    private static function pick(array $options): string
    {
        return $options[array_rand($options)];
    }

    private static function firstName(Guest $guest): string
    {
        return trim(explode(' ', trim($guest->name))[0]) ?: $guest->name;
    }

    // Who to talk to once the automatic chat is over: the event's planner, if she has a phone loaded
    private static function contactLine(?Event $event): string
    {
        $planner = $event?->planner;
        $digits = preg_replace('/[^\d]/', '', (string) ($planner->phone ?? ''));
        if ($planner && strlen($digits) >= 8) {
            $local = str_starts_with($digits, '595') ? '0' . substr($digits, 3) : $digits;
            return "Para cualquier consulta, comunicate con {$planner->name} al {$local}.";
        }
        return 'Para cualquier consulta, comunicate directamente con los organizadores del evento.';
    }

    private static function automaticChatNote(?Event $event): string
    {
        return "\n\n🤖 _Este es un chat automático de confirmación y finaliza acá._ " . self::contactLine($event);
    }

    /**
     * Ensures every automated bot reply clearly identifies itself as an automatic assistant
     * (never duplicating the badge if the message already states it).
     */
    public static function withBotSignature(string $reply, ?Event $event = null, bool $includeContact = false): string
    {
        $trimmed = rtrim($reply);
        if ($trimmed === '') {
            return $reply;
        }
        if (preg_match('/(asistente autom[aá]tic|chat autom[aá]tic|mensaje autom[aá]tic|🤖)/iu', $trimmed)) {
            return $trimmed;
        }

        $footer = $includeContact
            ? "\n\n🤖 _Asistente automático de confirmaciones._ " . self::contactLine($event)
            : "\n\n🤖 _Asistente automático de confirmaciones._";

        return $trimmed . $footer;
    }

    // The guest writes again after answering: one clear notice that nobody answers this chat
    public static function chatFinished(Guest $guest, ?Event $event): string
    {
        return "¡Hola, " . self::firstName($guest) . "! 🤖 Este es un *chat automático* de confirmación y ya finalizó: tu respuesta quedó registrada ✅"
            . "\n\nPor este chat no podemos responder mensajes. " . self::contactLine($event);
    }

    // ───────── Attendance ─────────

    public static function confirmed(Guest $guest, Event $event, bool $askHeadcount = false): string
    {
        $hosts = self::hosts($event);
        $name = self::firstName($guest);
        $count = self::isPlural($hosts) ? 'cuentan' : 'cuenta';

        $opening = self::pick([
            "¡Qué alegría, {$name}! 🎉 {$hosts} ya {$count} con vos para celebrar juntos.",
            "¡Genial, {$name}! 🥂 Tu lugar en la fiesta de {$hosts} ya está reservado.",
            "¡Qué lindo que vengas, {$name}! ✨ {$hosts} se van a poner muy felices.",
        ]);
        if (!self::isPlural($hosts)) {
            $opening = str_replace("{$hosts} se van a poner muy felices", "{$hosts} se va a poner muy feliz", $opening);
        }

        $text = $opening
            . "\n\n🎟️ *Tu pase de ingreso*\nTe lo dejamos en esta imagen: mostralo en la recepción y vas a poder entrar sin filas.";

        // Group invitation: first how many are coming (the menu question comes after)
        $places = (int) $guest->passes;
        if ($places > 1 && $askHeadcount) {
            return $text . "\n\n" . self::headcountQuestion($places);
        }
        if ((int) $guest->confirmed_passes > 1) {
            $text .= " Sirve para las *{$guest->confirmed_passes} personas*.";
        }

        return $text . self::menuOrEnd($guest);
    }

    // Next step after the attendance: the menu question, or the end of the chat when the event doesn't ask it
    // (the guest's state was already set: see Event::botAsksDietary)
    private static function menuOrEnd(Guest $guest): string
    {
        return $guest->conversation_state === 'completed'
            ? "\n\n¡Te esperamos! 🥂" . self::automaticChatNote($guest->event)
            : "\n\n" . self::menuQuestion();
    }

    private static function menuQuestion(): string
    {
        return "🍽️ Una última cosita: ¿tenés alguna restricción alimentaria? (celíaco, vegetariano, sin lactosa…). Contanos, o respondé *Ninguna*.";
    }

    // ───────── How many people of a group invitation are coming ─────────

    private static function headcountQuestion(int $places): string
    {
        return "👥 Tu invitación es para *{$places} personas*. ¿Cuántos van a ir? Respondé con el número (del 1 al {$places}) o *Todos*.";
    }

    public static function askHeadcountAgain(Guest $guest): string
    {
        return "¡Perdón, " . self::firstName($guest) . "! 😊 No llegamos a entender cuántos van a ir.\n\n" . self::headcountQuestion((int) $guest->passes);
    }

    public static function headcountSaved(Guest $guest, int $people): string
    {
        $places = (int) $guest->passes;
        $text = $people === 1
            ? "¡Perfecto, " . self::firstName($guest) . "! Anotamos *1 persona* 🙌"
            : "¡Perfecto, " . self::firstName($guest) . "! Anotamos *{$people} personas* 🙌 El mismo pase sirve para todos.";
        if ($people < $places) {
            $text .= "\nSi al final se suma alguien, avisanos (tenés hasta {$places} lugares).";
        }

        return $text . self::menuOrEnd($guest);
    }

    // Didn't understand twice: keep the whole invitation and move on
    public static function headcountKeptAll(Guest $guest): string
    {
        $places = (int) $guest->passes;

        return "¡Gracias, " . self::firstName($guest) . "! 😊 Dejamos reservados los *{$places} lugares*. Si van menos, escribinos por ejemplo *Somos 2* y lo actualizamos."
            . self::menuOrEnd($guest);
    }

    // "Somos 2" after having confirmed
    public static function headcountUpdated(Guest $guest, int $people): string
    {
        return "¡Listo, " . self::firstName($guest) . "! 👥 Actualizamos tu confirmación a *{$people} " . ($people === 1 ? 'persona' : 'personas') . "*. Tu pase sigue siendo el mismo.";
    }

    public static function headcountTooMany(Guest $guest, Event $event): string
    {
        $places = (int) $guest->passes;
        $hosts = self::hosts($event);

        return "¡Gracias por avisar, " . self::firstName($guest) . "! 💛 Tu invitación es para *{$places} " . ($places === 1 ? 'persona' : 'personas') . "*."
            . ($places > 1 ? " ¿Cuántos van a ir? (del 1 al {$places})" : '')
            . "\nSi necesitás sumar a alguien más, se lo consultamos a {$hosts} y te respondemos por acá.";
    }

    // They say more people are coming than the invitation has (often a confusion: another number of the same
    // family, a list that was corrected...): no contradicting them, a person checks it and answers
    public static function headcountReview(Guest $guest, Event $event): string
    {
        return "¡Gracias por avisar, " . self::firstName($guest) . "! 💛 Lo revisamos con " . self::hosts($event)
            . " y te confirmamos por acá en breve.";
    }

    public static function declined(Guest $guest, Event $event, ?\Carbon\Carbon $changeUntil = null): string
    {
        $hosts = self::hosts($event);
        $name = self::firstName($guest);
        $plural = self::isPlural($hosts);
        $them = $plural ? 'acompañarlos' : 'acompañarla';

        $text = self::pick([
            "Muchas gracias por avisarnos, {$name} 💛 {$hosts} " . ($plural ? 'lamentan' : 'lamenta') . " que no puedas {$them} y " . ($plural ? 'agradecen' : 'agradece') . " mucho tu cariño.",
            "Gracias por contarnos, {$name} 💛 Te vamos a extrañar. {$hosts} " . ($plural ? 'valoran' : 'valora') . " muchísimo que te hayas tomado el tiempo de avisar.",
            "Entendemos, {$name} 💛 Gracias por avisar con tanto cariño. Se lo hacemos llegar a {$hosts}.",
        ]);

        if ($changeUntil) {
            $text .= "\n\nSi al final podés ir, avisá a los organizadores antes del {$changeUntil->format('d/m')} y lo actualizan con mucho gusto.";
        }

        return $text . self::automaticChatNote($event);
    }

    // Unknown answer before responding: a friendly question, clearly identifying the automatic bot
    public static function askAttendance(Guest $guest, Event $event): string
    {
        $hosts = self::hosts($event);
        $name = self::firstName($guest);
        $them = self::isPlural($hosts) ? 'acompañarlos' : 'acompañarla';

        return "¡Hola, {$name}! 🤖 Soy el *asistente automático de confirmaciones* de {$hosts}. Nos encantaría saber si vas a poder {$them} en su celebración."
            . "\n\nRespondé con:\n*1* — ¡Sí, voy!\n*2* — No voy a poder";
    }

    public static function attendanceQuestion(): string
    {
        return "¿Vas a poder acompañarnos? Respondé con:\n*1* — ¡Sí, voy!\n*2* — No voy a poder";
    }

    // "¿Hasta cuándo puedo responder?" before answering
    public static function deadlineInfo(Guest $guest, \Carbon\Carbon $deadline): string
    {
        return "¡Hola, " . self::firstName($guest) . "! 😊 Podés responder hasta el *" . $deadline->locale('es')->isoFormat('D [de] MMMM') . "*."
            . "\n\n" . self::attendanceQuestion();
    }

    // "¿Tengo un lugar para alguien más?" before answering: the places it has, and a person answers the rest
    public static function placesInfo(Guest $guest, Event $event): string
    {
        $places = max(1, (int) $guest->passes);

        return "¡Hola, " . self::firstName($guest) . "! 😊 Tu invitación es para *{$places} " . ($places === 1 ? 'persona' : 'personas') . "*."
            . " Le pasamos tu consulta a la organización para que te responda."
            . "\n\n" . self::attendanceQuestion();
    }

    // Long personal message we couldn't read as yes/no
    public static function thanksAndAskAttendance(Guest $guest, Event $event): string
    {
        $name = self::firstName($guest);
        $hosts = self::hosts($event);

        return "¡Gracias por tu mensaje, {$name}! 💌 Se lo hacemos llegar a {$hosts}."
            . "\n\nPara dejar anotada tu respuesta, escribinos *1* si vas a poder ir o *2* si no vas a poder.";
    }

    // ───────── Menu ─────────

    public static function askMenu(Guest $guest): string
    {
        $name = self::firstName($guest);

        return "¡Hola, {$name}! 😊 Ya te estamos esperando 🎉"
            . "\n\nPara que la comida sea perfecta para vos: ¿tenés alguna restricción alimentaria? (celíaco, vegetariano, sin lactosa…). Contanos, o respondé *Ninguna*.";
    }

    public static function thanksAndAskMenu(Guest $guest, Event $event): string
    {
        $name = self::firstName($guest);
        $hosts = self::hosts($event);

        return "¡Gracias por tu mensaje, {$name}! 💌 Se lo hacemos llegar a {$hosts}."
            . "\n\nY para que la comida sea perfecta para vos: ¿tenés alguna restricción alimentaria? Contanos, o respondé *Ninguna*.";
    }

    // Event with rsvp_fields.bot_document: last step of the bot conversation after confirming
    public static function documentQuestion(): string
    {
        return "📋 Un último dato para la lista de ingreso: ¿nos pasás tu *número de cédula*? (solo los números, ej: *1234567*)";
    }

    public static function askDocumentAgain(Guest $guest): string
    {
        return "¡Perdón, " . self::firstName($guest) . "! 😊 No encontramos un número de cédula en tu mensaje.\n\n" . self::documentQuestion();
    }

    // "Yo ya confirmé" while the ID number is being asked
    public static function confirmedOnlyDocumentMissing(Guest $guest): string
    {
        return "¡Sí, " . self::firstName($guest) . "! Tu asistencia ya está confirmada ✅"
            . "\n\n📋 Solo nos falta tu *número de cédula* para la lista de ingreso (solo los números, ej: *1234567*).";
    }

    // ID number sent at any point of the chat (e.g. asked in the invitation text): thanks + the pending step
    public static function documentReceived(Guest $guest, string $document, string $currentState): string
    {
        $reply = "¡Gracias, " . self::firstName($guest) . "! Anotamos tu cédula *{$document}* ✅";
        if ($currentState === 'awaiting_count') {
            $reply .= "\n\n" . self::headcountQuestion(max(1, (int) $guest->passes));
        } elseif ($currentState === 'awaiting_dietary') {
            $reply .= "\n\n" . self::menuQuestion();
        }
        return $reply;
    }

    // Bot that only takes the ID number (confirmation happens elsewhere): what this chat is for
    public static function documentOnlyNotice(Guest $guest, Event $event): string
    {
        return "¡Hola, " . self::firstName($guest) . "! 😊 Por este chat solo recibimos tu *número de cédula* para la lista de ingreso: respondé solo con los números (ej: *1234567*)."
            . "\n\nTu mensaje ya le llegó a la organización.";
    }

    // Bot that only takes the ID number: saved, and the automatic chat ends here
    public static function documentOnlySaved(Guest $guest, Event $event, string $document): string
    {
        return "¡Gracias, " . self::firstName($guest) . "! Anotamos tu cédula *{$document}* ✅"
            . self::automaticChatNote($event);
    }

    public static function documentSaved(Guest $guest, Event $event, string $document): string
    {
        return "¡Gracias, " . self::firstName($guest) . "! Anotamos tu cédula *{$document}* ✅"
            . "\n\n¡Nos vemos en la fiesta! 🥂"
            . self::automaticChatNote($event);
    }

    public static function documentSkipped(Guest $guest, Event $event): string
    {
        return "¡Sin problema, " . self::firstName($guest) . "! 😊 La organización te va a contactar para completar ese dato."
            . "\n\n¡Nos vemos en la fiesta! 🥂"
            . self::automaticChatNote($event);
    }

    // The bot is about to ask for the ID number: the reply must not say the chat ends here
    public static function withoutChatEndNote(string $reply): string
    {
        return rtrim(preg_replace('/\n*🤖 _Este es un chat automático de confirmación y finaliza acá\._.*$/su', '', $reply));
    }

    public static function menuSaved(Guest $guest, Event $event, ?string $diet): string
    {
        $name = self::firstName($guest);
        $menu = $diet
            ? "Anotamos tu menú: *{$diet}* 🍽️ Le avisamos a la cocina."
            : "Perfecto, menú estándar para vos 🍽️";

        return "¡Gracias, {$name}! {$menu}"
            . "\n\nTe dejamos de nuevo tu pase 🎟️ por las dudas. ¡Nos vemos en la fiesta! 🥂"
            . self::automaticChatNote($event);
    }

    // The AI's reply asks about the menu (in an event that doesn't ask it)
    public static function asksMenu(string $reply): bool
    {
        return self::withoutMenuQuestion($reply) !== trim($reply);
    }

    // The AI's reply without the sentences that ask about the menu; "" when it said nothing else
    public static function withoutMenuQuestion(string $reply): string
    {
        $food = '/restricci[oó]n|cel[ií]ac|vegetarian|vegan|lactosa|gluten|al[eé]rgi|intoleran|\bdieta|com[eé]s de todo|men[uú] especial/iu';
        $asks = '/\?|\b(?:cont[aá](?:nos|me)|dec[ií](?:nos|me)|avis[aá](?:nos|me)|indic[aá](?:nos|me)|coment[aá](?:nos|me)|respond[eé](?:nos|me)?|escrib[ií](?:nos|me))\b/iu';
        $removed = false;
        $lines = [];
        foreach (preg_split('/\R/u', trim($reply)) as $line) {
            $kept = [];
            $afterQuestion = false;
            foreach (preg_split('/(?<=[.!?…])\s+|\s*(?=¿)/u', $line, -1, PREG_SPLIT_NO_EMPTY) as $part) {
                $isMenu = preg_match($food, $part) && preg_match($asks, $part)
                    // What follows the question: "(celíaco, vegetariano…)", "Contanos, o respondé *Ninguna*"
                    || $afterQuestion && (preg_match('/^\(/u', $part) && preg_match($food, $part) || preg_match('/\bningun[ao]\b/iu', $part));
                if (!$isMenu) {
                    $kept[] = $part;
                    $afterQuestion = false;
                    continue;
                }
                // What introduces it: "Una última cosita: ¿...?", "Es a las 21, ¿...?"
                if ($kept && str_starts_with($part, '¿')) {
                    $before = array_pop($kept);
                    if (!preg_match('/:\s*$/u', $before)) {
                        $before = preg_replace('/(?:[\s,;]+y)?[\s,;]*$/u', '', $before);
                        if (preg_match('/[\p{L}\p{N}]/u', $before) && !preg_match('/^y$/iu', trim($before))) {
                            $kept[] = $before;
                        }
                    }
                }
                $removed = $afterQuestion = true;
            }
            $lines[] = implode(' ', $kept);
        }
        if (!$removed) {
            return trim($reply);
        }
        $text = trim(preg_replace('/\n{3,}/', "\n\n", implode("\n", $lines)));

        return preg_match('/[\p{L}\p{N}]/u', $text) ? $text : '';
    }

    // Confirmed guest who writes while the ID number is still to be asked (the question is added after this)
    public static function alreadyConfirmed(Guest $guest): string
    {
        return '¡Hola, ' . self::firstName($guest) . '! 😊 Tu asistencia ya está confirmada ✅';
    }

    // ───────── After answering ─────────

    public static function thanksForComment(Guest $guest, Event $event, bool $attending): string
    {
        $name = self::firstName($guest);
        $hosts = self::hosts($event);

        return $attending
            ? self::pick([
                "¡Gracias por tu mensaje, {$name}! 💛 Se lo hacemos llegar a {$hosts}. ¡Te esperamos!",
                "¡Qué lindo mensaje, {$name}! 💛 Se lo pasamos a {$hosts}. ¡Nos vemos en la fiesta!",
            ])
            : self::pick([
                "Gracias por tu cariño, {$name} 💛 Se lo vamos a hacer llegar a {$hosts}.",
                "Qué lindas palabras, {$name} 💛 Se las pasamos a {$hosts}, " . (self::isPlural($hosts) ? 'les' : 'le') . " va a llegar al corazón.",
            ]);
    }

    public static function eventInfo(Guest $guest, Event $event): string
    {
        $name = self::firstName($guest);
        $hosts = self::hosts($event);
        $day = $event->event_date ? \Carbon\Carbon::parse($event->event_date)->locale('es')->isoFormat('dddd D [de] MMMM') : null;

        return "¡Hola, {$name}! 😊 Te dejamos los datos de la celebración de {$hosts}:"
            . ($day ? "\n📅 " . ucfirst($day) : '')
            . (!empty($event->location) ? "\n📍 {$event->location}" : '')
            . "\n\nSi tu consulta es sobre otra cosa, se la pasamos a los organizadores para que te respondan.";
    }

    public static function passAgain(Guest $guest): string
    {
        return "¡Claro, " . self::firstName($guest) . "! 🎟️ Acá tenés tu pase de ingreso: mostralo en la recepción el día de la fiesta.";
    }

    // Pass sent when the planner confirms the guest from the panel, or re-sent from the app
    public static function passMessage(Guest $guest, Event $event, bool $isResend): string
    {
        $name = self::firstName($guest);
        $hosts = self::hosts($event);

        $intro = $isResend
            ? "¡Hola, {$name}! 👋 Te reenviamos tu pase para la celebración de {$hosts}."
            : "¡Hola, {$name}! 🎉 ¡Qué alegría que vengas a la celebración de {$hosts}!";
        $people = $guest->groupSize();

        $text = $intro
            . "\n\n🎟️ *Tu pase de ingreso*" . ($people > 1 ? " (válido para {$people} personas)" : '')
            . "\nMostralo en la recepción y vas a poder entrar sin filas. ¡Te esperamos!";

        return $event->hasDigitalInvitation()
            ? $text
            : $text . "\n\n🤖 _Mensaje automático del asistente de confirmaciones._";
    }

    // The number of people was wrong in an earlier message (corrected list): apology with the right amount
    public static function countCorrection(Guest $guest, Event $event): string
    {
        $places = max(1, (int) $guest->passes);
        $text = "¡Hola, " . self::firstName($guest) . "! 🙏 Te pedimos disculpas por la confusión: revisamos la lista de invitados de la celebración de "
            . self::hosts($event) . " y tu invitación es para *{$places} " . ($places === 1 ? 'persona' : 'personas') . "*.";

        $confirmed = (int) $guest->confirmed_passes;
        if ($confirmed > 0 && $confirmed !== $places) {
            if ($event->hasDigitalInvitation()) {
                $text .= "\n\nTenemos confirmadas *{$confirmed}*. Si cambia, podés actualizar tu respuesta desde tu invitación web: " . url('/confirmar/' . $guest->token);
            } else {
                $text .= "\n\nTenemos confirmadas *{$confirmed}*. Si cambia, respondé este mensaje y lo actualizamos.";
            }
        }

        $closing = "\n\nTu pase de ingreso sigue siendo el mismo. ¡Gracias por tu comprensión! 💛";
        return $event->hasDigitalInvitation()
            ? $text . $closing
            : $text . $closing . "\n\n🤖 _Mensaje automático del asistente de confirmaciones._";
    }

    // ───────── Other situations ─────────

    public static function eventPassed(Guest $guest, Event $event): string
    {
        $day = $event->event_date ? \Carbon\Carbon::parse($event->event_date)->format('d/m/Y') : null;

        return "¡Hola, " . self::firstName($guest) . "! 💛 La celebración de " . self::hosts($event) . ($day ? " fue el {$day}" : ' ya pasó') . "."
            . "\n\n¡Muchas gracias por tu mensaje y por tanto cariño!";
    }

    public static function eventPaused(Guest $guest): string
    {
        return "¡Hola, " . self::firstName($guest) . "! 😊 Por el momento no estamos recibiendo confirmaciones para este evento."
            . " Si necesitás algo, comunicate directamente con los organizadores.";
    }

    // Voice note / image / video / sticker sent without text
    public static function cannotProcessMedia(Guest $guest, ?Event $event, string $mediaType, string $currentState): string
    {
        $name = self::firstName($guest);
        $what = $mediaType === 'audio'
            ? 'escuchar notas de voz'
            : 'ver archivos o stickers sin texto';

        $intro = "¡Hola, {$name}! 😊 Por este chat automático no podemos {$what}, así que te pedimos que nos escribas en *texto*.";

        if ($currentState === 'awaiting_count') {
            return $intro . "\n\n" . self::headcountQuestion(max(1, (int) $guest->passes));
        }
        if ($currentState === 'awaiting_dietary') {
            return $intro . "\n\n" . self::menuQuestion();
        }
        if ($currentState === 'awaiting_document') {
            return $intro . "\n\n" . self::documentQuestion();
        }
        if ($currentState === 'completed') {
            return $intro . "\n\n" . self::contactLine($event);
        }

        return $intro . "\n\n¿Vas a poder acompañarnos? Respondé con:\n*1* — ¡Sí, voy!\n*2* — No voy a poder";
    }

    // Conditional / hesitant reply ("si consigo niñera voy", "todavía no sé", "te aviso mañana")
    public static function uncertainAttendance(Guest $guest, ?Event $event): string
    {
        $name = self::firstName($guest);
        $deadline = $event?->rsvpDeadline();
        $until = $deadline && now()->lessThanOrEqualTo($deadline)
            ? " Tenés tiempo hasta el *{$deadline->format('d/m')}*."
            : '';

        return "¡Sin problema, {$name}! 😊 Tomate tu tiempo para definirlo.{$until}"
            . "\n\nCuando ya sepas con seguridad, escribinos *1* si vas a poder ir o *2* si no vas a poder.";
    }

    // Courtesy / emoji reply while asked about dietary restrictions ("¡Gracias!", "🙌", "Genial!")
    public static function thanksAskMenuAgain(Guest $guest): string
    {
        $name = self::firstName($guest);

        return "¡Gracias a vos, {$name}! 😊 Solo para dejarlo anotado para la cocina: ¿tenés alguna restricción alimentaria (celíaco, vegetariano, sin lactosa…) o comés de todo (*Ninguna*)?";
    }

    // Reminder sent automatically (or from the app) to guests who haven't answered yet
    public static function reminder(Event $event, string $greeting, string $deadlineText): string
    {
        $wait = self::isPlural(self::hosts($event)) ? 'esperan' : 'espera';

        $base = "{$greeting} 💌 {pareja} todavía {$wait} tu respuesta para su celebración, ¡y nos encantaría contar con vos!"
            . ($deadlineText ? "\n\n⏰ Podés confirmar hasta el {$deadlineText}." : '')
            . "\n📍 {lugar}";

        if ($event->hasDigitalInvitation()) {
            return $base . "\n\n💌 Ingresá a tu invitación web para confirmar tu asistencia:\n{link}";
        }

        return $base . "\n\nRespondé este mensaje con:\n*1* — ¡Sí, voy!\n*2* — No voy a poder";
    }
}
