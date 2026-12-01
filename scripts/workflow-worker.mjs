// Run as a separate local process. In production use a secured scheduled job.
const base = process.env.WORKFLOW_BASE_URL || 'http://127.0.0.1:3000';
const secret = process.env.WORKFLOW_WORKER_SECRET;
if (!secret || secret.length < 32) throw new Error('WORKFLOW_WORKER_SECRET must be configured securely');
console.log('Workflow worker started; polling every 15 seconds.');
while (true) {
  try {
    const response = await fetch(new URL('/api/internal/workflow', base), { method: 'POST', headers: { authorization: `Bearer ${secret}` }, signal: AbortSignal.timeout(60_000) });
    if (!response.ok) console.error(`Workflow tick returned ${response.status}; retrying.`);
    else { const result = await response.json(); if (result.postings?.length) console.log(JSON.stringify(result)); }
  } catch { console.error('Workflow endpoint unavailable; retrying.'); }
  await new Promise(resolve => setTimeout(resolve, 15_000));
}
