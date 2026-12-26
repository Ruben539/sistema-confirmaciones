// Event whose digital invitation was made elsewhere (event.external_invitation_url): the bot reminds that link and
// asks only for the data chosen in the settings. Same rules and texts as app/Services/ExternalInvitation.php.
import { readRsvpFields } from './components/RsvpFieldsPicker';

export const EXTERNAL_FIRST_TEXT = '¡Hola {nombre}! 💌 Todos los datos de la celebración de {pareja} están en tu invitación digital:\n{link}\n\n{pedido}';

export const usesExternalInvitation = (event) => Boolean(event?.external_invitation_url?.trim()) && !event?.has_digital_invitation;

export const asksAttendance = (rsvpFields) => readRsvpFields(rsvpFields).bot_attendance;

export const askedData = (rsvpFields) => {
    const fields = readRsvpFields(rsvpFields);
    return [fields.bot_document && 'document', fields.bot_dietary && 'dietary'].filter(Boolean);
};

// What the guest still has to give (it may have come in the Excel)
export const missingData = (event, guest) => askedData(event?.rsvp_fields).filter((key) => (
    !String((key === 'document' ? guest.document_number : guest.dietary_restrictions) || '').trim()
));

// Who can get a reminder: one who didn't answer or, with an external invitation, a confirmed one with data missing
export const canRemind = (event, guest) => Boolean(guest.phone) && guest.whatsapp_status === 'sent' && (
    usesExternalInvitation(event)
        ? (guest.status === 'pending' && asksAttendance(event.rsvp_fields)) || (['pending', 'confirmed'].includes(guest.status) && missingData(event, guest).length > 0)
        : guest.status === 'pending'
);

// What the guest has to answer: "1" / "2" and the data missing or, once confirmed, only the data
export const requestText = (missing, confirmed = false) => {
    const document = missing.includes('document');
    const dietary = missing.includes('dietary');
    const later = dietary ? ' Después te preguntamos por la comida.' : '';
    if (!confirmed) {
        const options = 'Respondé este mensaje con:\n*1* — ¡Sí, voy!\n*2* — No voy a poder';
        if (document) return `${options}\n\n📋 Si venís, mandanos también tu *número de cédula* (solo los números, ej: *1234567*) para la lista de ingreso.${later}`;
        if (dietary) return `${options}\n\n🍽️ Si venís, contanos también si tenés alguna *restricción alimentaria* (celíaco, vegetariano, sin lactosa…).`;
        return options;
    }
    if (document) return `📋 Para la lista de ingreso, respondé este mensaje con tu *número de cédula* (solo los números, ej: *1234567*).${later}`;
    return dietary ? '🍽️ Para organizar la comida, contanos si tenés alguna *restricción alimentaria* (celíaco, vegetariano, sin lactosa…) o respondé *Ninguna*.' : '';
};

/** First message as a guest gets it. missing: data to ask; confirmed: "1 / 2" isn't asked; values: { nombre, pareja, lugar, lugares, fecha_limite } */
export const externalFirstMessage = ({ text, url, missing, confirmed = false, values }) => {
    let out = (text?.trim() || EXTERNAL_FIRST_TEXT).split('{pedido}').join(requestText(missing, confirmed));
    if (!out.includes('{link}') && !(url && out.includes(url))) out += '\n\n💌 {link}';
    out = out.replace(/\n{3,}/g, '\n\n').trim();
    return Object.entries({ ...values, link: url }).reduce((t, [k, v]) => t.split(`{${k}}`).join(v || ''), out);
};
