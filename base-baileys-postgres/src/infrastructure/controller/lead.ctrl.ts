import { Request, Response } from "express";
import { LeadCreate } from "../../application/lead.create";

class LeadCtrl {
  constructor(private readonly leadCreator: LeadCreate) {}

  public sendCtrl = async ({ body }: Request, res: Response) => {
    try {
      const { message, phone, groupJid, mediaUrl } = body;
      const response = await this.leadCreator.sendMessageAndSave({ message, phone, groupJid, mediaUrl });
      res.send(response);
    } catch (error: any) {
      const detail = error?.message || "Error desconocido";
      console.error("[LeadCtrl] Error al enviar mensaje:", error);
      const status = detail.includes("no está registrado en WhatsApp") ? 422 : 500;
      res.status(status).send({ error: "No se pudo enviar el mensaje", detail });
    }
  };
}

export default LeadCtrl;
