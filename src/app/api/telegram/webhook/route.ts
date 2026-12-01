import { NextResponse } from "next/server";
import { revalidatePath } from "next/cache";
import { authorizedTelegramActor, handleTelegramCallback, telegramApi, telegramConfiguration, validWebhookSecret } from "@/lib/telegram";
export const runtime = "nodejs";
export async function POST(request: Request) {
  if (!telegramConfiguration().live || !validWebhookSecret(request.headers.get("x-telegram-bot-api-secret-token"))) return NextResponse.json({ error: "Unauthorized" }, { status: 401 });
  const text = await request.text();
  if (text.length > 32_768) return NextResponse.json({ error: "Too large" }, { status: 413 });
  let update;
  try { update = JSON.parse(text); } catch { return NextResponse.json({ error: "Invalid JSON" }, { status: 400 }); }
  const callback = update.callback_query;
  if (!callback) return NextResponse.json({ ok: true });
  try {
    const actor = await authorizedTelegramActor(String(callback.from?.id || ""), String(callback.message?.chat?.id || ""), callback.message?.chat?.type);
    if (typeof callback.data !== "string" || callback.data.length > 64) return NextResponse.json({ error: "Invalid callback" }, { status: 400 });
    const result = await handleTelegramCallback(callback.data, actor.id);
    revalidatePath("/", "layout");
    try {
      await telegramApi("answerCallbackQuery", { callback_query_id: callback.id, text: "Request checked" });
      await telegramApi("editMessageText", { chat_id: callback.message.chat.id, message_id: callback.message.message_id, text: result.text, reply_markup: { inline_keyboard: result.buttons } });
    } catch { /* A retried callback is single-use; never repeat a financial action to retry UI delivery. */ }
    return NextResponse.json({ ok: true });
  } catch { return NextResponse.json({ error: "Forbidden" }, { status: 403 }); }
}
