"use server";
import { requireAdmin } from "@/lib/auth";
import { telegramMockMode, handleTelegramCallback, type TelegramMessage } from "@/lib/telegram";
import { revalidatePath } from "next/cache";
export async function simulateTelegramAction(_previous: TelegramMessage | null, form: FormData): Promise<TelegramMessage> {
  const admin = await requireAdmin();
  if (!telegramMockMode() || admin.id !== process.env.TELEGRAM_ADMIN_DB_USER_ID) throw new Error("Local Telegram simulation is disabled or unauthorized");
  const result = await handleTelegramCallback(String(form.get("token") || ""), admin.id);
  revalidatePath("/", "layout");
  return result;
}
