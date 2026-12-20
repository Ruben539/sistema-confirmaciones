import { ContainerBuilder } from "node-dependency-injection";
import { LeadCreate } from "../application/lead.create";
import { ChatbotService } from "../application/chatbot.service";
import LeadCtrl from "./controller/lead.ctrl";
import MysqlRepository from "./repositories/mysql.repository";
import { ConversacionPostgresRepository } from "./repositories/conversacion.mysql.repository";
import { TicketPostgresRepository } from "./repositories/ticket.postgres.repository";
import { BaileysTransporter } from "./repositories/baileys.repository";

const container = new ContainerBuilder();

container.register("ws.transporter", BaileysTransporter);
const wsTransporter = container.get("ws.transporter") as BaileysTransporter;

container.register("db.repository", MysqlRepository);
const dbRepository = container.get("db.repository");

container.register("conversacion.repository", ConversacionPostgresRepository);
const conversacionRepository = container.get("conversacion.repository");

container.register("ticket.repository", TicketPostgresRepository);
const ticketRepository = container.get("ticket.repository");

container
  .register("lead.creator", LeadCreate)
  .addArgument([dbRepository, wsTransporter]);

const leadCreator = container.get("lead.creator");

container
  .register("chatbot.service", ChatbotService)
  .addArgument(conversacionRepository)
  .addArgument(wsTransporter)
  .addArgument(ticketRepository);

const chatbotService = container.get("chatbot.service") as ChatbotService;

import axios from "axios";
import fs from "fs";

interface LaravelRsvpPayload {
  phone: string;
  message: string;
  isLid: boolean;
  mediaType?: string;
  audioBase64?: string;
  audioMime?: string;
}

async function sendToLaravelRsvp(data: LaravelRsvpPayload) {
  const candidateUrls: string[] = [];

  // 1. Dominio oficial del servidor en producción
  candidateUrls.push("https://confirmaciones.factosystem.com.py/api/rsvp/incoming-whatsapp");

  // 2. Variables de entorno si están definidas
  if (process.env.LARAVEL_API_URL) {
    candidateUrls.push(process.env.LARAVEL_API_URL);
  }
  if (process.env.LARAVEL_URL) {
    const base = process.env.LARAVEL_URL.replace(/\/$/, "");
    candidateUrls.push(`${base}/api/rsvp/incoming-whatsapp`);
  }

  // 3. Candidatos locales en el servidor (Nginx en puerto 80 / Artisan en puerto 8000)
  candidateUrls.push("http://127.0.0.1/api/rsvp/incoming-whatsapp");
  candidateUrls.push("http://127.0.0.1:8000/api/rsvp/incoming-whatsapp");
  candidateUrls.push("http://localhost/api/rsvp/incoming-whatsapp");

  // De-duplicate URLs
  const uniqueUrls = Array.from(new Set(candidateUrls));

  const payload: Record<string, unknown> = {
    phone: data.phone,
    message: data.message,
    is_lid: data.isLid,
    // Which bot (WhatsApp number) got it: Laravel answers this guest from the panel through the same one
    session: process.env.BOT_SESSION || "default",
  };
  if (data.mediaType) payload.media_type = data.mediaType;
  if (data.audioBase64) {
    payload.audio_base64 = data.audioBase64;
    payload.audio_mime = data.audioMime || "audio/ogg";
  }

  // Whisper + OpenAI chat completion may take a bit longer when transcribing a voice note
  const timeoutMs = data.audioBase64 ? 25000 : 15000;

  for (const url of uniqueUrls) {
    try {
      console.log(`[Baileys RSVP] Enviando webhook de ${data.phone} a Laravel (${url})...`);
      // Laravel rejects the webhook without the shared secret (WHATSAPP_WEBHOOK_SECRET on both sides)
      const headers: Record<string, string> = {};
      if (process.env.WHATSAPP_WEBHOOK_SECRET) headers['X-Webhook-Secret'] = process.env.WHATSAPP_WEBHOOK_SECRET;
      const res = await axios.post(url, payload, { timeout: timeoutMs, headers });
      return res;
    } catch (err: any) {
      if (err.response) {
        console.warn(`[Baileys RSVP] Laravel respondió con estado HTTP ${err.response.status} en ${url}`);
        return err.response;
      }
      console.warn(`[Baileys RSVP] Falló conexión a ${url} (${err.code || err.message}). Probando alternativa...`);
    }
  }

  throw new Error("No se pudo conectar a ningún endpoint local ni remoto de Laravel");
}

// ─── Burst Debounce (agrupa globos consecutivos enviados en pocos segundos) ────
interface PendingBatch {
  phone: string;
  texts: string[];
  mediaType?: string;
  audioPath?: string;
  isLid: boolean;
  replyJid?: string;
  groupJid?: string;
  firstAt: number;
  timer?: NodeJS.Timeout;
}

const DEBOUNCE_MS = Math.max(0, Number(process.env.BOT_DEBOUNCE_MS ?? 4500));
const MAX_DEBOUNCE_MS = Math.max(DEBOUNCE_MS, Number(process.env.BOT_MAX_DEBOUNCE_MS ?? 12000));
const pendingBatches = new Map<string, PendingBatch>();
const inFlightByPhone = new Map<string, Promise<void>>();

const INSTANT_QUICK_REPLIES = new Set(["1", "1️⃣", "2", "2️⃣", "ver invitacion", "ver invitación"]);

function safeUnlink(filePath?: string) {
  if (!filePath) return;
  try {
    if (fs.existsSync(filePath)) fs.unlinkSync(filePath);
  } catch (_) {}
}

function enqueuePhoneFlush(batch: PendingBatch) {
  const prev = inFlightByPhone.get(batch.phone) ?? Promise.resolve();
  const next = prev
    .catch(() => {})
    .then(() => processBatch(batch))
    .finally(() => {
      if (inFlightByPhone.get(batch.phone) === next) {
        inFlightByPhone.delete(batch.phone);
      }
    });
  inFlightByPhone.set(batch.phone, next);
}

async function processBatch(batch: PendingBatch) {
  const combinedMessage = batch.texts.join("\n").trim();
  let audioBase64: string | undefined;

  if (batch.audioPath && fs.existsSync(batch.audioPath)) {
    try {
      const buf = fs.readFileSync(batch.audioPath);
      if (buf.length > 0 && buf.length <= 5 * 1024 * 1024) {
        audioBase64 = buf.toString("base64");
      }
    } catch (e) {
      console.warn(`[Baileys RSVP] No se pudo leer el audio temporal ${batch.audioPath}:`, (e as Error).message);
    } finally {
      safeUnlink(batch.audioPath);
    }
  }

  try {
    const res = await sendToLaravelRsvp({
      phone: batch.phone,
      message: combinedMessage,
      isLid: batch.isLid,
      mediaType: batch.mediaType,
      audioBase64,
      audioMime: audioBase64 ? "audio/ogg" : undefined,
    });

    if (res && res.data && res.data.reply) {
      console.log(`[Baileys RSVP] Respuesta enviada a ${batch.phone}: ${res.data.reply.slice(0, 50)}...${res.data.media_url ? ' [QR adjunto]' : ''}`);
      await wsTransporter.sendMsg({
        phone: batch.phone,
        replyJid: batch.replyJid,
        groupJid: batch.groupJid,
        message: res.data.reply,
        mediaUrl: res.data.media_url,
      });
    } else {
      console.log(`[Baileys RSVP] Laravel no generó respuesta para ${batch.phone} (data: ${JSON.stringify(res?.data || {})})`);
    }
  } catch (error: any) {
    console.error(`[Baileys RSVP Error] No se pudo procesar respuesta para ${batch.phone}:`, error?.message || error);
  }
}

// Integración con Laravel: Procesamiento de respuestas de invitados (con debounce de ráfagas y soporte de audio)
wsTransporter.onMessage = async (phone: string, message: string, groupJid?: string, isMentioned?: boolean, mediaType?: string, mediaPath?: string, replyJid?: string) => {
  // Sin número real (@lid sin senderPn), "phone" es el LID: Laravel lo resuelve o le pide el número al invitado
  const isLid = !!replyJid && replyJid.endsWith("@lid");
  const trimmed = (message || "").trim();
  const audioPath = mediaType === "audio" ? mediaPath : undefined;

  const existing = pendingBatches.get(phone);
  const isInstantQuick = !existing && !audioPath && !mediaType && INSTANT_QUICK_REPLIES.has(trimmed.toLowerCase());

  if (DEBOUNCE_MS === 0 || isInstantQuick) {
    enqueuePhoneFlush({
      phone,
      texts: trimmed ? [trimmed] : [],
      mediaType,
      audioPath,
      isLid,
      replyJid,
      groupJid,
      firstAt: Date.now(),
    });
    return;
  }

  if (existing) {
    if (existing.timer) clearTimeout(existing.timer);
    if (trimmed) existing.texts.push(trimmed);
    if (mediaType) existing.mediaType = mediaType;
    if (audioPath) {
      safeUnlink(existing.audioPath);
      existing.audioPath = audioPath;
    }
    if (replyJid) existing.replyJid = replyJid;
    if (groupJid) existing.groupJid = groupJid;

    const elapsed = Date.now() - existing.firstAt;
    const remaining = Math.max(300, Math.min(DEBOUNCE_MS, MAX_DEBOUNCE_MS - elapsed));
    existing.timer = setTimeout(() => {
      pendingBatches.delete(phone);
      enqueuePhoneFlush(existing);
    }, remaining);
    return;
  }

  const batch: PendingBatch = {
    phone,
    texts: trimmed ? [trimmed] : [],
    mediaType,
    audioPath,
    isLid,
    replyJid,
    groupJid,
    firstAt: Date.now(),
  };
  batch.timer = setTimeout(() => {
    pendingBatches.delete(phone);
    enqueuePhoneFlush(batch);
  }, DEBOUNCE_MS);
  pendingBatches.set(phone, batch);
};

container.register("lead.ctrl", LeadCtrl).addArgument(leadCreator);

export default container;
