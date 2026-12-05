<?php
declare(strict_types=1);

namespace FmbTest;

use Fmb\Ledger;

/**
 * Receipt reference rule (original: transaction.reference ?? transaction.id). The record id is a storage key and differs
 * between the two apps, so the parity comparison uses seeded references; this test covers the fallback on its own.
 */
final class ReceiptReferenceTest
{
    public function testAReferenceIsShownAsItIs(): void
    {
        Assert::same('FMB-PARITY-01', Ledger::receiptReference(['id' => 42, 'reference' => 'FMB-PARITY-01']));
    }

    public function testWithoutAReferenceTheRecordIdIsShown(): void
    {
        Assert::same('42', Ledger::receiptReference(['id' => 42, 'reference' => null]), 'null reference');
        Assert::same('42', Ledger::receiptReference(['id' => 42, 'reference' => '']), 'empty reference');
        Assert::same('42', Ledger::receiptReference(['id' => 42]), 'reference key absent');
    }

    public function testTheRecordIdIsAlwaysAString(): void
    {
        Assert::same('7', Ledger::receiptReference(['id' => '7', 'reference' => null]));
    }
}
