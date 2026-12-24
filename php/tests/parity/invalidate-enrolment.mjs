// CI cleanup (original app, SQLite): clears the disposable enrollments' pending authenticator secrets.
// Usage: node invalidate-enrolment.mjs <path to the SQLite file>. Prints counts only.
import { DatabaseSync } from 'node:sqlite';

const db = new DatabaseSync(process.argv[2]);
const cleared = db.prepare('UPDATE User SET mfaPendingSecretEncrypted = NULL, mfaPendingExpiresAt = NULL WHERE mfaPendingSecretEncrypted IS NOT NULL OR mfaPendingExpiresAt IS NOT NULL').run();
const left = db.prepare('SELECT COUNT(*) AS n FROM User WHERE mfaPendingSecretEncrypted IS NOT NULL').get();
console.log(`original enrolment cleanup: pending secrets cleared=${Number(cleared.changes)} pending secrets left=${Number(left.n)}`);
db.close();
