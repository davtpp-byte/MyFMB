import "server-only";
import { db } from "@/lib/db";
import { postDuePayments } from "@/lib/payment-workflow";
import { collectNotifications, dispatchNotifications } from "@/lib/telegram";
export async function runWorkflowTick() {
  const postings = await postDuePayments();
  await collectNotifications();
  await dispatchNotifications();
  const event = await db.processorEvent.findUnique({ where: { id: "workflow-heartbeat" } });
  if (event) await db.processorEvent.update({ where: { id: event.id }, data: { createdAt: new Date() } });
  else {
    try { await db.processorEvent.create({ data: { id: "workflow-heartbeat", provider: "LOCAL_WORKFLOW", type: "TICK" } }); }
    catch { /* another worker recorded the same heartbeat */ }
  }
  return { postings };
}
