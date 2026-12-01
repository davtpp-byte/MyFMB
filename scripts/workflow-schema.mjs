import { readFileSync } from 'node:fs';
export function applyWorkflowSchema(db) {
  const sql = readFileSync(new URL('../prisma/workflow.sqlite.sql', import.meta.url), 'utf8');
  for (const statement of sql.split(';').map(s => s.trim()).filter(Boolean)) {
    const column = /^ALTER TABLE "Transaction" ADD COLUMN "([^"]+)"/.exec(statement)?.[1];
    if (column && db.prepare('PRAGMA table_info("Transaction")').all().some(c => c.name === column)) continue;
    db.exec(statement);
  }
}
