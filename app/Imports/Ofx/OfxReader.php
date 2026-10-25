<?php

namespace App\Imports\Ofx;

use App\Imports\ImportFileException;
use App\Imports\StatementRow;
use App\Imports\TextEncoding;
use App\Money\AmountException;
use App\Money\AmountParser;
use App\Money\Currency;

/**
 * Reads OFX 1.x (SGML), OFX 2.x (XML) and QFX files: bank and credit card
 * statements, one or several accounts per file.
 *
 * For each account it reads the bank's ids (institution, routing id, account
 * number and type), the currency, the dates covered, the bank's own balance
 * (LEDGERBAL, compared read-only after the import: mockup question KM12) and
 * every transaction: its date (DTPOSTED, or DTUSER when a bank leaves the
 * posted date out), its signed amount, the bank's id for it (FITID), the
 * bank's text (NAME, or PAYEE's name, or the memo when the name is empty) and
 * the memo.
 *
 * Quirks of real banks' files that it handles, each told in a note:
 * - no header, a header with CR-only or mixed line ends, or junk before <OFX>;
 * - Windows-1252 text (CHARSET:1252) as well as UTF-8, with or without a mark;
 * - SGML values without closing tags, mixed with closed ones, and groups left open;
 * - "&" written raw in names ("PG&E");
 * - QFX's Intuit tags (INTU.BID is the institution id when FID is missing);
 * - amounts written "+45.00", "-1,234.56" or with a decimal comma ("-12,50");
 * - a card file that writes purchases as plus amounts and payments as minus:
 *   when every DEBIT is plus and every CREDIT minus, Keep reverses the signs
 *   (and the balance's), and says so;
 * - the same FITID twice in one file: an exact repeat is offered as a
 *   possible duplicate of the earlier row; a different transaction under a
 *   reused id gets a numbered id of its own, so it is not mistaken for the first;
 * - transactions without a FITID, which are then compared by date, amount and
 *   description instead;
 * - a statement in another currency, or one the bank marks as failed, which
 *   is refused with the reason;
 * - a web page saved with an .ofx name (a bank's sign-in page), an
 *   investment-only file, and a sign-on error, which are refused with the reason.
 *
 * Rows it cannot read keep their place with the reason: a date that is not a
 * real date, a missing or unreadable amount, an amount of zero, or a
 * correction that deletes an earlier transaction.
 */
final class OfxReader
{
    public function read(string $bytes): OfxFile
    {
        [$text, $encoding] = TextEncoding::decode($bytes);
        $notes = [];
        $start = stripos($text, '<OFX>');

        if ($start === false) {
            $start = stripos($text, '<OFX ');
        }

        if ($start === false) {
            if (preg_match('/<\s*(html|!doctype html)/i', $text) === 1) {
                throw new ImportFileException("This file is a web page, not a statement. The bank's site may have signed you out before the download finished. Sign in again and download the file once more.");
            }

            throw new ImportFileException('This is not an OFX or QFX file: it has no <OFX> section. If it came from your bank as a spreadsheet, choose CSV instead.');
        }

        $header = substr($text, 0, $start);
        $version = $this->version($header);

        if ($version === null) {
            $notes[] = 'The file has no OFX header. Keep read it from its <OFX> section.';
        }

        $parser = new OfxParser;
        $ofx = $parser->parse(substr($text, $start));
        array_push($notes, ...$parser->notes);

        $this->refuseFailedSignOn($ofx);

        $institutionName = $ofx->get('SIGNONMSGSRSV1/SONRS/FI/ORG');
        $institutionId = $ofx->get('SIGNONMSGSRSV1/SONRS/FI/FID');
        $intuitId = $ofx->get('SIGNONMSGSRSV1/SONRS/INTU.BID');
        $isQfx = $intuitId !== null || preg_match('/<INTU\./i', $text) === 1;
        $institutionId ??= $intuitId;

        $responses = $this->statementsInFileOrder($ofx);

        if ($responses === []) {
            if ($ofx->findAll('INVSTMTRS') !== []) {
                throw new ImportFileException('This file holds an investment account. Keep 0.1 imports bank and credit card statements only.');
            }

            $failed = $this->failedStatement($ofx);

            throw new ImportFileException($failed ?? 'This file holds no bank or credit card statement.');
        }

        if ($ofx->findAll('INVSTMTRS') !== []) {
            $notes[] = 'The file also holds an investment account, which Keep 0.1 does not import; it was left out.';
        }

        // A response the bank marks as failed holds no statement: say so, rather than pass over it.
        foreach (['STMTTRNRS' => 'STMTRS', 'CCSTMTTRNRS' => 'CCSTMTRS'] as $wrapper => $inner) {
            foreach ($ofx->findAll($wrapper) as $response) {
                $problem = $response->child($inner) === null ? $this->statusProblem($response->child('STATUS')) : null;

                if ($problem !== null) {
                    $notes[] = 'One more statement in the file could not be read: '.lcfirst($problem).' Download it again later.';
                }
            }
        }

        // Transactions are numbered across the whole file, so each has its own row number.
        $statements = [];
        $line = 0;

        foreach ($responses as $position => [$node, $kind, $wrapper]) {
            $statements[] = $this->statement($position + 1, $node, $kind, $wrapper, $institutionId, $institutionName, $line);
        }

        return new OfxFile($version, $isQfx, $institutionName, $institutionId, $statements, $encoding, $notes);
    }

    /** The version from an OFX 1.x header (VERSION:102) or an OFX 2.x processing instruction (VERSION="220"). */
    private function version(string $header): ?string
    {
        if (preg_match('/<\?OFX[^>]*\bVERSION\s*=\s*"(\d+)"/i', $header, $m) === 1) {
            return $m[1];
        }

        if (preg_match('/(?:^|[\r\n\s])VERSION\s*:\s*(\d+)/i', $header, $m) === 1) {
            return $m[1];
        }

        return null;
    }

    private function refuseFailedSignOn(OfxNode $ofx): void
    {
        $status = $ofx->child('SIGNONMSGSRSV1')?->child('SONRS')?->child('STATUS');

        if ($status === null) {
            return;
        }

        $code = $status->get('CODE');
        $severity = strtoupper((string) $status->get('SEVERITY'));

        if ($severity === 'ERROR' || ($code !== null && ! in_array($code, ['0', '1'], true) && $severity !== 'INFO' && $severity !== 'WARN')) {
            $message = $status->get('MESSAGE');

            throw new ImportFileException(sprintf(
                'The bank says the download failed (code %s%s). Download the file from your bank again.',
                $code ?? 'none',
                $message === null ? '' : ': '.$message,
            ));
        }
    }

    /** The reason a failed statement response gives, if there is one. */
    private function failedStatement(OfxNode $ofx): ?string
    {
        foreach (['STMTTRNRS', 'CCSTMTTRNRS'] as $tag) {
            foreach ($ofx->findAll($tag) as $response) {
                $reason = $this->statusProblem($response->child('STATUS'));

                if ($reason !== null) {
                    return $reason;
                }
            }
        }

        return null;
    }

    private function statusProblem(?OfxNode $status): ?string
    {
        if ($status === null) {
            return null;
        }

        $severity = strtoupper((string) $status->get('SEVERITY'));
        $code = $status->get('CODE');

        if ($severity !== 'ERROR') {
            return null;
        }

        $message = $status->get('MESSAGE');

        return sprintf('The bank marks this statement as failed (code %s%s), so it holds nothing to import.', $code ?? 'none', $message === null ? '' : ': '.$message);
    }

    /**
     * The bank (STMTRS) and card (CCSTMTRS) statements in the order they
     * appear, each with the element that wraps it (normally STMTTRNRS or
     * CCSTMTTRNRS, which holds its STATUS). Some banks leave the wrapper out.
     *
     * @return list<array{0: OfxNode, 1: string, 2: OfxNode}>
     */
    private function statementsInFileOrder(OfxNode $ofx): array
    {
        $found = [];
        $walk = function (OfxNode $node) use (&$walk, &$found): void {
            foreach ($node->children as $child) {
                if ($child->name === 'STMTRS' || $child->name === 'CCSTMTRS') {
                    $found[] = [$child, $child->name === 'STMTRS' ? OfxAccountRef::BANK : OfxAccountRef::CARD, $node];

                    continue;
                }

                $walk($child);
            }
        };
        $walk($ofx);

        return $found;
    }

    private function statement(int $position, OfxNode $node, string $kind, OfxNode $wrapper, ?string $institutionId, ?string $institutionName, int &$line): OfxStatement
    {
        $notes = [];
        $from = $node->child($kind === OfxAccountRef::BANK ? 'BANKACCTFROM' : 'CCACCTFROM');
        $accountId = (string) $from?->get('ACCTID');
        $ref = new OfxAccountRef(
            $kind,
            $institutionId,
            $institutionName,
            $from?->get('BANKID'),
            $accountId,
            $kind === OfxAccountRef::BANK ? $from?->get('ACCTTYPE') : 'CREDITCARD',
        );

        $currency = $node->get('CURDEF') === null ? null : strtoupper((string) $node->get('CURDEF'));
        $list = $node->child('BANKTRANLIST');
        [$startDate] = OfxDate::parse($list?->get('DTSTART'));
        [$endDate] = OfxDate::parse($list?->get('DTEND'));

        $rows = [];
        $badZones = 0;

        foreach ($list?->children ?? [] as $child) {
            if ($child->name !== 'STMTTRN') {
                continue;
            }

            $line++;
            $rows[] = $this->row($line, $child);
            $badZones += OfxDate::zoneIsReadable($child->get('DTPOSTED') ?? $child->get('DTUSER')) ? 0 : 1;
        }

        if ($badZones > 0) {
            $notes[] = sprintf('%d %s a time zone Keep could not read; the day as written was used.', $badZones, $badZones === 1 ? 'date has' : 'dates have');
        }

        $ledger = null;
        $ledgerDate = null;
        $amountText = $node->get('LEDGERBAL/BALAMT');

        if ($amountText !== null) {
            try {
                $ledger = AmountParser::parse($amountText);
                [$ledgerDate] = OfxDate::parse($node->get('LEDGERBAL/DTASOF'));
                $ledgerDate ??= $endDate;
            } catch (AmountException) {
                $notes[] = "The bank's balance, \"{$amountText}\", could not be read, so it can't be compared.";
            }
        }

        if ($this->signsAreReversed($list)) {
            $rows = array_map(static fn (StatementRow $row): StatementRow => $row->reversed(), $rows);
            $ledger = $ledger?->negated();
            $notes[] = 'This file writes purchases as plus amounts and payments as minus amounts, the other way round from the OFX rule. Keep reversed the signs, and the balance\'s too.';
        }

        [$rows, $fitidNotes] = $this->sortOutRepeatedIds($rows);
        array_push($notes, ...$fitidNotes);

        $withoutId = count(array_filter($rows, static fn (StatementRow $row): bool => $row->isReadable() && $row->fitid === null));
        if ($withoutId > 0) {
            $notes[] = sprintf('%d %s no bank id, so %s checked for duplicates by date, amount and description instead.', $withoutId, $withoutId === 1 ? 'transaction has' : 'transactions have', $withoutId === 1 ? 'it is' : 'they are');
        }

        $error = in_array($wrapper->name, ['STMTTRNRS', 'CCSTMTTRNRS'], true) ? $this->statusProblem($wrapper->child('STATUS')) : null;
        $installCurrency = Currency::current()->code;

        if ($error === null && $currency !== null && $currency !== $installCurrency) {
            $error = "This account's statement is in {$currency}, and Keep keeps this install's money in {$installCurrency}, one currency for everything, so it can't be imported.";
        }

        if ($error === null && $accountId === '') {
            $error = 'The file does not say which account this statement is for (it has no account number).';
        }

        return new OfxStatement($position, $ref, $currency, $startDate, $endDate, $ledger, $ledgerDate, $rows, $notes, $error);
    }

    private function row(int $line, OfxNode $node): StatementRow
    {
        $raw = $node->describe();
        $fitid = $node->get('FITID');
        $name = $node->get('NAME') ?? $node->get('PAYEE/NAME') ?? $node->get('PAYEE') ?? $node->get('EXTDNAME');
        $memo = $node->get('MEMO');
        $check = $node->get('CHECKNUM');

        if ($name === null && $memo !== null) {
            [$name, $memo] = [$memo, null];
        }

        if ($name === null && $check !== null) {
            $name = "Check {$check}";
        }

        $name ??= $node->get('TRNTYPE') === null ? null : ucfirst(strtolower((string) $node->get('TRNTYPE')));
        $text = $name === null ? null : trim((string) preg_replace('/\s+/u', ' ', $name));

        [$date, $dateProblem] = OfxDate::parse($node->get('DTPOSTED') ?? $node->get('DTUSER'));

        if ($dateProblem !== null) {
            return new StatementRow($line, null, null, $text, $memo, $fitid, $raw, $dateProblem);
        }

        if (strtoupper((string) $node->get('CORRECTACTION')) === 'DELETE') {
            return new StatementRow($line, $date, null, $text, $memo, $fitid, $raw, 'The bank marks this as a correction that removes an earlier transaction. Keep 0.1 does not apply corrections; delete that transaction by hand if it is in Keep.');
        }

        $amountText = $node->get('TRNAMT');

        if ($amountText === null) {
            return new StatementRow($line, $date, null, $text, $memo, $fitid, $raw, 'There is no amount.');
        }

        try {
            $amount = AmountParser::parse($amountText);
        } catch (AmountException $e) {
            return new StatementRow($line, $date, null, $text, $memo, $fitid, $raw, $e->getMessage());
        }

        if ($amount->isZero()) {
            return new StatementRow($line, $date, $amount, $text, $memo, $fitid, $raw, 'The amount is '.$amount->plain().', so it changes nothing.');
        }

        return new StatementRow($line, $date, $amount, $text, $memo, $fitid, $raw);
    }

    /**
     * Whether a statement writes every DEBIT as a plus amount and every CREDIT
     * as a minus amount: the signs the other way round. Needs at least two
     * such rows to judge.
     */
    private function signsAreReversed(?OfxNode $list): bool
    {
        $agree = 0;
        $disagree = 0;

        foreach ($list?->children ?? [] as $child) {
            if ($child->name !== 'STMTTRN') {
                continue;
            }

            $type = strtoupper((string) $child->get('TRNTYPE'));
            $amount = (string) $child->get('TRNAMT');

            if (! in_array($type, ['DEBIT', 'CREDIT'], true) || ! AmountParser::isAmount($amount)) {
                continue;
            }

            $money = AmountParser::parse($amount);

            if ($money->isZero()) {
                continue;
            }

            $plus = $money->isPositive();
            ($type === 'CREDIT') === $plus ? $agree++ : $disagree++;
        }

        return $agree === 0 && $disagree >= 2;
    }

    /**
     * Rows that reuse a FITID within the file: an exact repeat is marked as
     * repeating the earlier row; a different transaction gets "#2", "#3"...
     * added to its id.
     *
     * @param  list<StatementRow>  $rows
     * @return array{0: list<StatementRow>, 1: list<string>}
     */
    private function sortOutRepeatedIds(array $rows): array
    {
        $seen = [];
        $repeats = 0;
        $reused = 0;
        $result = [];

        foreach ($rows as $row) {
            if ($row->fitid === null) {
                $result[] = $row;

                continue;
            }

            $id = $row->fitid;
            $seen[$id] ??= [];

            foreach ($seen[$id] as $earlier) {
                if ($earlier->date === $row->date && $earlier->amount?->minor() === $row->amount?->minor()
                    && StatementRow::comparable($earlier->bankText) === StatementRow::comparable($row->bankText)) {
                    $repeats++;
                    $result[] = $row->repeating($earlier->line);
                    $seen[$id][] = $row;

                    continue 2;
                }
            }

            if ($seen[$id] !== []) {
                $reused++;
                $result[] = $row->withFitid($id.'#'.(count($seen[$id]) + 1));
            } else {
                $result[] = $row;
            }

            $seen[$id][] = $row;
        }

        $notes = [];

        if ($repeats > 0) {
            $notes[] = sprintf('%d %s the bank id and details of an earlier row in this file; %s shown as possible %s.', $repeats, $repeats === 1 ? 'row repeats' : 'rows repeat', $repeats === 1 ? 'it is' : 'they are', $repeats === 1 ? 'duplicate' : 'duplicates');
        }

        if ($reused > 0) {
            $notes[] = sprintf('The bank used the same id for %d different %s; Keep numbered the later ones so each is kept apart.', $reused + 1, 'transactions');
        }

        return [$result, $notes];
    }
}
