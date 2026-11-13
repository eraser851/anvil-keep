<?php

namespace Tests\Concerns;

use App\Accounts\AccountKind;
use App\Accounts\AccountService;
use App\Categories\CategoryService;
use App\Imports\ImportRequest;
use App\Imports\ImportService;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Money\Money;
use App\Transactions\TransactionService;

/**
 * Small made-up households for the tests of Keep 0.3's fixes: an account,
 * a typed transaction, a starter category, and an OFX file written in the
 * test, so each test shows exactly the rows it is about.
 */
trait MakesSmallHouseholds
{
    protected function account(string $name = 'Test checking', AccountKind $kind = AccountKind::Checking, string $opening = '0', string $on = '2026-01-31'): Account
    {
        return app(AccountService::class)->add($name, $kind, Money::of($opening), $on);
    }

    /** A starter category by its label, "Food › Groceries"; the starter set is added first. */
    protected function starter(string $label): Category
    {
        app(CategoryService::class)->installStarterSet();
        [$group, $name] = explode(" \u{203A} ", $label);

        return Category::query()->where('name', $name)->whereHas('group', fn ($q) => $q->where('name', $group))->sole();
    }

    protected function typed(Account $account, string $date, string $amount, string $payee, ?Category $category = null, ?string $memo = null): Transaction
    {
        return app(TransactionService::class)->add($account, $date, Money::of($amount), $payee, $category?->id, $memo);
    }

    protected function imports(): ImportService
    {
        return app(ImportService::class);
    }

    /**
     * A request for an OFX 2.2 file with these rows, for one checking account.
     *
     * @param  list<array{0: string, 1: string, 2: string, 3?: string|null}>  $rows  date (YYYY-MM-DD), amount, bank's text, bank id
     */
    protected function ofx(Account $account, array $rows, string $fileName = 'statement.ofx', ?string $token = null): ImportRequest
    {
        $lines = '';

        foreach ($rows as $row) {
            $lines .= '<STMTTRN><TRNTYPE>'.(str_starts_with($row[1], '-') ? 'DEBIT' : 'CREDIT').'</TRNTYPE>'
                .'<DTPOSTED>'.str_replace('-', '', $row[0]).'120000</DTPOSTED>'
                .'<TRNAMT>'.$row[1].'</TRNAMT>'
                .(($row[3] ?? null) === null ? '' : '<FITID>'.$row[3].'</FITID>')
                .'<NAME>'.htmlspecialchars($row[2], ENT_XML1).'</NAME></STMTTRN>'."\n";
        }

        $dates = array_column($rows, 0);
        $bytes = '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<?OFX OFXHEADER="200" VERSION="220" SECURITY="NONE" OLDFILEUID="NONE" NEWFILEUID="NONE"?>'."\n"
            .'<OFX><SIGNONMSGSRSV1><SONRS><STATUS><CODE>0</CODE><SEVERITY>INFO</SEVERITY></STATUS><DTSERVER>20261101</DTSERVER><LANGUAGE>ENG</LANGUAGE>'
            .'<FI><ORG>Juniper Test Bank</ORG><FID>4242</FID></FI></SONRS></SIGNONMSGSRSV1>'."\n"
            .'<BANKMSGSRSV1><STMTTRNRS><TRNUID>0</TRNUID><STATUS><CODE>0</CODE><SEVERITY>INFO</SEVERITY></STATUS><STMTRS><CURDEF>USD</CURDEF>'
            .'<BANKACCTFROM><BANKID>999000111</BANKID><ACCTID>0000-4242-0042</ACCTID><ACCTTYPE>CHECKING</ACCTTYPE></BANKACCTFROM>'."\n"
            .'<BANKTRANLIST><DTSTART>'.str_replace('-', '', min($dates)).'</DTSTART><DTEND>'.str_replace('-', '', max($dates)).'</DTEND>'."\n"
            .$lines
            .'</BANKTRANLIST></STMTRS></STMTTRNRS></BANKMSGSRSV1></OFX>'."\n";

        return $token === null
            ? new ImportRequest($fileName, $bytes, $account->id)
            : new ImportRequest($fileName, $bytes, $account->id, pendingToken: $token);
    }
}
