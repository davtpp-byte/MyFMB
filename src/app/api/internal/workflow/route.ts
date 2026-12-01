import { timingSafeEqual } from "node:crypto";
import { NextResponse } from "next/server";
import { revalidatePath } from "next/cache";
import { runWorkflowTick } from "@/lib/workflow-worker";
export const runtime = "nodejs";
export const dynamic = "force-dynamic";
export async function POST(request: Request) {
  const secret = process.env.WORKFLOW_WORKER_SECRET;
  const expected = `Bearer ${secret || ""}`;
  const actual = request.headers.get("authorization") || "";
  if (!secret || secret.length < 32 || Buffer.byteLength(actual) !== Buffer.byteLength(expected) || !timingSafeEqual(Buffer.from(actual), Buffer.from(expected))) return NextResponse.json({ error: "Unauthorized" }, { status: 401 });
  try {
    const result = await runWorkflowTick();
    revalidatePath("/", "layout");
    return NextResponse.json(result);
  } catch {
    return NextResponse.json({ error: "Worker failed. Retry required." }, { status: 500 });
  }
}
