// Targeted local-only browser smoke test; run after local:workflow:setup and server startup.
// Uses normal signed sessions for seeded test identities; it adds no authentication bypass route.
import assert from 'node:assert/strict';
import { mkdirSync, readFileSync } from 'node:fs';
import { DatabaseSync } from 'node:sqlite';
import { SignJWT } from 'jose';
import { chromium } from 'playwright';
const env = Object.fromEntries(readFileSync('.env.local','utf8').split('\n').filter(l=>l.includes('=')).map(l=>{const i=l.indexOf('=');return [l.slice(0,i),l.slice(i+1)]}));
if (env.DATABASE_URL !== 'file:./local-preview.db' || env.LOCAL_WORKFLOW_TEST_MODE !== 'true' || process.env.NETLIFY) throw new Error('This smoke test is local-preview only');
const BASE = process.env.BASE_URL || 'http://127.0.0.1:3000';
const db = new DatabaseSync('prisma/local-preview.db');
db.exec('PRAGMA busy_timeout = 5000;');
const original = db.prepare('SELECT balance FROM Account WHERE id=?').get('local-jordan-checking').balance;
const originalAlex = db.prepare('SELECT balance FROM Account WHERE id=?').get('local-checking').balance;
const refs = ['browser_ach','browser_normal','adminwire_browser_callback'];
let browser;
try {
  let launch = { headless: true };
  try { const { default: serverChromium } = await import(process.env.CHROMIUM_MODULE || '@sparticuz/chromium'); launch = { ...launch, args: serverChromium.args, executablePath: await serverChromium.executablePath() }; } catch { /* Standard Playwright browser if installed. */ }
  browser = await chromium.launch(launch);
  const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
  const page = await context.newPage();
  const browserErrors = [];
  page.on('pageerror',e=>{ browserErrors.push(e.message); console.error('Browser error at', page.url(), e.message); });
  await page.goto(`${BASE}/admin`); assert.match(page.url(), /\/login/);
  async function session(context, id) {
    const jwt = await new SignJWT({ sub: id, kind: 'session' }).setProtectedHeader({alg:'HS256'}).setIssuedAt().setExpirationTime('10m').sign(new TextEncoder().encode(env.AUTH_SECRET));
    await context.addCookies([{name:'fmb_session_v2',value:jwt,url:BASE,httpOnly:true,sameSite:'Lax'}]);
  }
  await session(context,'local-admin');
  await page.goto(`${BASE}/admin`);
  await page.getByRole('heading',{name:'Admin workspace',exact:true}).waitFor();
  assert.equal(await page.locator('#payments').isVisible(),false);
  assert.equal(await page.locator('[data-admin-mode]').getAttribute('data-admin-mode'),'NORMAL');
  await page.getByRole('button',{name:'Real-life mode',exact:true}).click();
  await page.locator('[data-admin-mode="REAL_LIFE"]').waitFor();
  await page.locator('button[name=mode]:not([disabled])').first().waitFor();
  assert.equal(await page.locator('[data-admin-mode]').evaluate(el=>getComputedStyle(el).backgroundColor),'rgb(240, 253, 250)');
  await page.getByRole('button',{name:'Normal mode',exact:true}).click();
  await page.locator('[data-admin-mode="NORMAL"]').waitFor();
  await page.locator('button[name=mode]:not([disabled])').first().waitFor();
  assert.equal(await page.locator('[data-admin-mode]').evaluate(el=>getComputedStyle(el).backgroundColor),'rgb(255, 255, 255)');
  await page.getByRole('link',{name:'Find a customer →'}).click();
  await page.waitForURL('**/admin?view=customers');
  await page.getByRole('combobox',{name:'Find a customer'}).fill('jordan');
  try { await page.getByRole('option').getByRole('button').click({timeout:5000}); }
  catch (error) { console.error('Customer selector debug:', await page.locator('body').innerText(), 'input=', await page.getByRole('combobox',{name:'Find a customer'}).inputValue()); throw error; }
  await page.waitForURL('**/admin?view=customers&customer=local-jordan');
  const directForm = page.locator('#payments form');
  await directForm.locator('[name=recipient]').selectOption('local-jordan-checking');
  await directForm.locator('[name=paymentMethod]').selectOption('WIRE');
  await directForm.locator('[name=senderName]').fill('Browser direct credit');
  await directForm.locator('[name=amount]').fill('4500000');
  await directForm.locator('[name=confirm]').check();
  await directForm.getByRole('button',{name:'Submit payment for approval'}).click();
  await page.waitForURL('**/admin?notice=credit-submitted');
  const direct = db.prepare('SELECT * FROM "Transaction" WHERE description=?').get('Browser direct credit');
  assert.equal(direct.status,'PENDING_APPROVAL');
  assert.equal(db.prepare('SELECT balance FROM Account WHERE id=?').get('local-jordan-checking').balance, original);
  const group = page.locator(`[data-group-key="ref:${direct.reference}"]`);
  await group.locator('summary').click();
  await group.getByRole('button',{name:'Approve and post now',exact:true}).click();
  assert.equal(db.prepare('SELECT status FROM "Transaction" WHERE id=?').get(direct.id).status,'PENDING_APPROVAL');
  await group.getByRole('button',{name:'Confirm: approve and post now',exact:true}).click();
  await page.waitForURL('**/admin?notice=approved');
  assert.equal(db.prepare('SELECT balance FROM Account WHERE id=?').get('local-jordan-checking').balance,original+450000000);
  console.log('PASS: direct $4.5m wire posts on approval, not before.');
  db.prepare('INSERT INTO "Transaction" (id,accountId,amount,type,category,description,paymentMethod,status,reference,createdAt) VALUES (?,?,?,?,?,?,?,?,?,?)').run('browser-normal','local-checking',1234,'DEPOSIT','TRANSFER','Normal customer ACH','ACH','PENDING_APPROVAL','browser_normal',Date.now());
  await page.reload();
  const normalCustomer = page.locator('[data-group-key="ref:browser_normal"]');
  await normalCustomer.locator('summary').click();
  assert.equal(await normalCustomer.locator('[name=postingDate]').count(),0);
  await normalCustomer.getByRole('button',{name:'Approve and post now',exact:true}).click();
  await normalCustomer.getByRole('button',{name:'Confirm: approve and post now',exact:true}).click();
  await normalCustomer.waitFor({state:'detached'});
  await page.waitForURL('**/admin?notice=approved');
  assert.equal(db.prepare('SELECT status FROM "Transaction" WHERE id=?').get('browser-normal').status,'COMPLETED');
  assert.equal(db.prepare('SELECT approvalMode FROM "Transaction" WHERE id=?').get('browser-normal').approvalMode,'NORMAL');
  console.log('PASS: Normal-mode customer ACH posts immediately without a posting date.');
  db.prepare('INSERT INTO "Transaction" (id,accountId,amount,type,category,description,paymentMethod,status,reference,createdAt) VALUES (?,?,?,?,?,?,?,?,?,?)').run('browser-ach','local-checking',5000,'DEPOSIT','TRANSFER','Browser customer ACH','ACH','PENDING_APPROVAL','browser_ach',Date.now());
  await page.reload();
  await page.getByRole('button',{name:'Real-life mode',exact:true}).click();
  await page.locator('[data-admin-mode="REAL_LIFE"]').waitFor();
  await page.locator('button[name=mode]:not([disabled])').first().waitFor();
  const scheduled = page.locator('[data-group-key="ref:browser_ach"]');
  await scheduled.locator('summary').click();
  await scheduled.getByRole('button',{name:'Review posting schedule'}).click();
  await scheduled.getByRole('button',{name:'Confirm scheduled approval'}).click();
  await page.waitForURL('**/admin?notice=scheduled');
  assert.equal(db.prepare('SELECT status FROM "Transaction" WHERE id=?').get('browser-ach').status,'PROCESSING');
  const originalSchedule = db.prepare('SELECT scheduledFor FROM "Transaction" WHERE id=?').get('browser-ach').scheduledFor;
  await page.getByRole('button',{name:'Normal mode',exact:true}).click();
  await page.locator('[data-admin-mode="NORMAL"]').waitFor();
  await page.locator('button[name=mode]:not([disabled])').first().waitFor();
  assert.equal(db.prepare('SELECT scheduledFor FROM "Transaction" WHERE id=?').get('browser-ach').scheduledFor,originalSchedule);
  assert.equal(db.prepare('SELECT status FROM "Transaction" WHERE id=?').get('browser-ach').status,'PROCESSING');
  console.log('PASS: mode switch changes page color; switching to Normal preserves the Real-life schedule.');
  assert.equal(db.prepare('SELECT balance FROM Account WHERE id=?').get('local-checking').balance,originalAlex+1234);
  const customerContext = await browser.newContext(); await session(customerContext,'local-alex');
  const customerPage = await customerContext.newPage(); await customerPage.goto(`${BASE}/dashboard`);
  await customerPage.locator('p:visible').filter({ hasText: 'Expected to post' }).first().waitFor();
  console.log('PASS: customer payment is Processing with expected date; balance remains unchanged.');
  db.prepare('INSERT INTO "Transaction" (id,accountId,amount,type,category,description,paymentMethod,status,reference,createdAt) VALUES (?,?,?,?,?,?,?,?,?,?)').run('browser-telegram','local-checking',7321,'DEPOSIT','TRANSFER','Browser Telegram credit','WIRE','PENDING_APPROVAL','adminwire_browser_callback',Date.now());
  async function tick() { const response = await fetch(`${BASE}/api/internal/workflow`,{method:'POST',headers:{authorization:`Bearer ${env.WORKFLOW_WORKER_SECRET}`}}); assert.equal(response.status,200); }
  await tick(); await page.goto(`${BASE}/admin?view=telegram`);
  const telegramCard = page.locator('div.rounded-xl').filter({hasText:'$73.21'});
  await telegramCard.getByRole('button',{name:'Approve',exact:true}).click();
  await page.getByRole('button',{name:'Normal mode · Post now',exact:true}).click();
  await page.getByRole('button',{name:'Confirm: approve and post now',exact:true}).click();
  await page.getByText(/Approved and posted\. The account balance/).waitFor();
  assert.equal(db.prepare('SELECT status FROM "Transaction" WHERE id=?').get('browser-telegram').status,'COMPLETED');
  console.log('PASS: local Telegram approval, confirmation and posting.');
  db.prepare('UPDATE "Transaction" SET scheduledFor=? WHERE id=?').run(Date.now()-1000,'browser-ach');
  await tick(); await tick();
  assert.equal(db.prepare('SELECT balance FROM Account WHERE id=?').get('local-checking').balance,originalAlex+1234+5000+7321);
  assert.equal(db.prepare('SELECT status FROM "Transaction" WHERE id=?').get('browser-ach').status,'COMPLETED');
  console.log('PASS: due worker posts automatically and does not double-post.');
  await page.goto(`${BASE}/admin?view=customers&customer=local-alex`);
  await page.setViewportSize({width:390,height:844});
  await page.getByRole('combobox',{name:'Admin section',exact:true}).selectOption('overview');
  await page.waitForURL('**/admin?view=overview&customer=local-alex');
  assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth>window.innerWidth),false);
  mkdirSync('.local-workflow',{recursive:true});
  await page.screenshot({path:'.local-workflow/admin-mobile.png',fullPage:true});
  await page.setViewportSize({width:1440,height:1000}); await page.screenshot({path:'.local-workflow/admin-desktop.png',fullPage:true});
  assert.deepEqual(browserErrors,[]);
  console.log('PASS: mobile navigation, no horizontal overflow, no browser runtime errors.');
} finally {
  await browser?.close();
  // Remove only these browser-test records; leave all seeded examples intact for manual testing.
  const directRows = db.prepare('SELECT reference FROM "Transaction" WHERE description=?').all('Browser direct credit');
  for (const row of directRows) refs.push(row.reference);
  for (const reference of refs) {
    db.prepare('DELETE FROM TelegramAction WHERE target=?').run(`ref:${reference}`);
    db.prepare('DELETE FROM AdminNotification WHERE target=?').run(`ref:${reference}`);
    db.prepare('DELETE FROM "Transaction" WHERE reference=?').run(reference);
  }
  db.prepare('UPDATE Account SET balance=? WHERE id=?').run(original,'local-jordan-checking');
  db.prepare('UPDATE Account SET balance=? WHERE id=?').run(originalAlex,'local-checking');
  db.close();
}
