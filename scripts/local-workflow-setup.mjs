// Isolated test identities only. Never touches dev.db or a hosted database.
import { DatabaseSync } from 'node:sqlite';
import { existsSync, readFileSync, writeFileSync } from 'node:fs';
import { randomBytes } from 'node:crypto';
import bcrypt from 'bcryptjs';
import { applyWorkflowSchema } from './workflow-schema.mjs';
if (process.env.NETLIFY || process.env.DATABASE_PROVIDER === 'postgresql') throw new Error('Local setup cannot run against a hosted environment');
const file = 'prisma/local-preview.db';
if (!existsSync(file)) {
  const source = new DatabaseSync('prisma/dev.db', { readOnly: true });
  const target = new DatabaseSync(file);
  for (const { sql } of source.prepare("SELECT sql FROM sqlite_master WHERE sql IS NOT NULL AND name NOT LIKE 'sqlite_%' ORDER BY type = 'index', rowid").all()) target.exec(sql);
  source.close(); target.close();
}
const db = new DatabaseSync(file); applyWorkflowSchema(db);
const now = Date.now();
const passwordHash = await bcrypt.hash('LocalPreview!2026', 10);
function user(id, email, first, last, role = 'CUSTOMER', status = 'APPROVED') {
  if (!db.prepare('SELECT id FROM User WHERE id = ?').get(id)) db.prepare('INSERT INTO User (id,email,username,usernameNormalized,passwordHash,firstName,lastName,role,enrollmentStatus,historyPaused,createdAt,updatedAt) VALUES (?,?,?,?,?,?,?,?,?,1,?,?)').run(id,email,email.split('@')[0],email.split('@')[0],passwordHash,first,last,role,status,now,now);
}
user('local-admin','local.admin@example.test','Preview','Admin','ADMIN');
user('local-alex','alex.morgan@example.test','Alex','Morgan');
user('local-jordan','jordan.lee@example.test','Jordan','Lee');
user('local-applicant','taylor.reed@example.test','Taylor','Reed','CUSTOMER','PENDING_APPROVAL');
for (const [id, userId, type, name, number, balance] of [
  ['local-checking','local-alex','CHECKING','Everyday Checking','900000000001',2500000],
  ['local-savings','local-alex','SAVINGS','Savings','900000000002',500000],
  ['local-jordan-checking','local-jordan','CHECKING','Everyday Checking','900000000003',1000000],
]) {
  if (!db.prepare('SELECT id FROM Account WHERE id=?').get(id)) {
    db.prepare('INSERT INTO Account (id,userId,type,name,accountNumber,routingNumber,balance,createdAt) VALUES (?,?,?,?,?,?,?,?)').run(id,userId,type,name,number,'021000021',balance,now);
    db.prepare('INSERT INTO "Transaction" (id,accountId,amount,type,category,description,status,balanceAfter,createdAt) VALUES (?,?,?,?,?,?,?,?,?)').run(id+'-opening',id,balance,'DEPOSIT','TRANSFER','Local test opening balance','COMPLETED',balance,now-86400000);
  }
}
for (const [id,accountId,amount,method,reference,description] of [
 ['local-pending-ach','local-checking',150000,'ACH','local_customer_ach','Customer deposit request'],
 ['local-pending-wire','local-checking',-25000,'WIRE','local_customer_wire','External wire transfer'],
 ['local-direct-credit','local-jordan-checking',450000000,'WIRE','adminwire_local_credit','Local test organization'],
]) {
 if (!db.prepare('SELECT id FROM "Transaction" WHERE id=?').get(id)) db.prepare('INSERT INTO "Transaction" (id,accountId,amount,type,category,description,paymentMethod,status,reference,createdAt) VALUES (?,?,?,?,?,?,?,?,?,?)').run(id,accountId,amount,amount>0?'DEPOSIT':'WITHDRAWAL','TRANSFER',description,method,'PENDING_APPROVAL',reference,now);
}
if (!db.prepare('SELECT id FROM ProductApplication WHERE id=?').get('local-product')) db.prepare('INSERT INTO ProductApplication (id,userId,kind,productCode,status,createdAt) VALUES (?,?,?,?,?,?)').run('local-product','local-alex','ACCOUNT','BUSINESS_CHECKING','PENDING_APPROVAL',now);
if (!db.prepare('SELECT id FROM ExternalAccount WHERE id=?').get('local-external')) db.prepare('INSERT INTO ExternalAccount (id,userId,institutionName,nickname,accountType,accountMask,status,createdAt) VALUES (?,?,?,?,?,?,?,?)').run('local-external','local-alex','Example Credit Union','External checking','CHECKING','4321','PENDING_APPROVAL',now);
db.close();
// Never overwrite an existing environment file or print its secrets.
if (!existsSync('.env.local')) writeFileSync('.env.local', [
 'DATABASE_PROVIDER=sqlite','DATABASE_URL=file:./local-preview.db',
 `AUTH_SECRET=${randomBytes(32).toString('hex')}`,`APP_ENCRYPTION_KEY=${randomBytes(32).toString('hex')}`,
 `WORKFLOW_WORKER_SECRET=${randomBytes(32).toString('hex')}`,
 'LOCAL_WORKFLOW_TEST_MODE=true','TELEGRAM_MODE=mock','TELEGRAM_ADMIN_DB_USER_ID=local-admin',
 'TELEGRAM_ADMIN_USER_ID=10001','TELEGRAM_ADMIN_CHAT_ID=10001','APP_BASE_URL=http://localhost:3000',
 'PREVIEW_DEMO_MODE=false','',
].join('\n'), { mode: 0o600 });
console.log('Local workflow database ready. Admin: local.admin@example.test; customers: alex.morgan@example.test / jordan.lee@example.test. Test-only passcode: LocalPreview!2026. Complete normal authenticator setup on first sign-in.');
