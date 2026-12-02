/**
 * CI-only: loads php/tests/parity/fixture.json into the ORIGINAL app's database (Prisma, SQLite) so both
 * apps show the same customer. Run from the repository root with DATABASE_PROVIDER=sqlite and
 * DATABASE_URL set. Refuses to run unless the database is the disposable CI file.
 *
 *   node php/tests/parity/seed-original.mjs php/tests/parity/fixture.json
 */
import { PrismaClient } from '@prisma/client';
import bcrypt from 'bcryptjs';
import fs from 'node:fs';

const url = process.env.DATABASE_URL ?? '';
if (process.env.DATABASE_PROVIDER !== 'sqlite' || !/parity\.db$/.test(url)) {
  throw new Error('Refusing to seed: this script only runs against the disposable CI parity database.');
}
const fixture = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'));
const db = new PrismaClient();
// One anchor for both apps: the workflow sets FIXTURE_ANCHOR once, so both show the same times.
const anchor = process.env.FIXTURE_ANCHOR ? Date.parse(process.env.FIXTURE_ANCHOR) : Date.now();
if (Number.isNaN(anchor)) throw new Error('FIXTURE_ANCHOR is not a valid time');
const now = anchor;
const at = (minutesAgo) => new Date(now - minutesAgo * 60000);

try {
  const userIds = {};
  for (const u of fixture.users) {
    await db.user.deleteMany({ where: { email: u.email } });
    const row = await db.user.create({
      data: {
        email: u.email,
        username: u.username,
        usernameNormalized: u.username ? u.username.toLowerCase() : null,
        passwordHash: bcrypt.hashSync(u.password, 10),
        firstName: u.firstName,
        lastName: u.lastName,
        role: u.role,
        enrollmentStatus: u.enrollmentStatus,
        mfaEnabled: false,
      },
    });
    userIds[u.key] = row.id;
  }
  const userId = userIds.customer;

  const accountIds = {};
  for (const a of fixture.accounts) {
    const row = await db.account.create({
      data: {
        userId,
        type: a.type,
        name: a.name,
        accountNumber: a.accountNumber,
        routingNumber: a.routingNumber,
        balance: a.balance,
        status: a.status,
        apy: a.apyBps === null ? null : a.apyBps / 100,
        createdAt: at(60 * 24 * 60),
      },
    });
    accountIds[a.key] = row.id;
  }

  for (const c of fixture.cards) {
    await db.card.create({
      data: {
        accountId: accountIds[c.account],
        last4: c.last4,
        brand: c.brand,
        kind: c.kind,
        status: c.status,
        dailyLimit: c.dailyLimit,
        spentToday: c.spentToday,
        creditLimit: c.creditLimit,
        createdAt: at(60 * 24 * 60),
      },
    });
  }

  for (const t of fixture.transactions) {
    const createdAt = at(t.minutesAgo);
    const posted = t.status === 'COMPLETED';
    await db.transaction.create({
      data: {
        accountId: accountIds[t.account],
        amount: t.amount,
        type: t.type,
        category: t.category,
        description: t.description,
        counterparty: t.counterparty,
        paymentMethod: t.paymentMethod,
        status: t.status,
        reference: t.reference ?? null,
        scheduledFor: t.scheduledDaysAhead ? new Date(now + t.scheduledDaysAhead * 86400000) : null,
        createdAt,
        postedAt: posted ? createdAt : null,
      },
    });
  }
  console.log(`seeded original: ${fixture.users.length} users, ${fixture.accounts.length} accounts, ${fixture.transactions.length} transactions`);
} finally {
  await db.$disconnect();
}
