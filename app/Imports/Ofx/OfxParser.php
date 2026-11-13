<?php

namespace App\Imports\Ofx;

/**
 * Reads the body of an OFX file into a tree of elements, for both kinds:
 *
 * - OFX 1.x is SGML: an element that holds a value has no closing tag
 *   ("<TRNAMT>-12.50" and then the next tag). Banks also close some of those
 *   and not others, which is allowed and happens.
 * - OFX 2.x is XML: every element is closed, and values use XML's escapes.
 *
 * One rule reads both: the aggregates (groups of elements) are a known list,
 * and anything else is a value element whose value runs to the next tag.
 * The parser is tolerant of what real banks' files do wrong, and records it:
 * - an aggregate left open (a missing "</STMTTRN>") is closed when the next
 *   one of the same name starts, or when its parent closes;
 * - a closing tag with nothing open to close is ignored;
 * - a value element with no value, which SGML does not allow, is read as empty;
 * - "&" not followed by a known escape (as in "PG&E") is kept as it is;
 * - tag names are read in upper case;
 * - comments and processing instructions are skipped.
 */
final class OfxParser
{
    /** The OFX aggregates Keep reads, or must step over, for bank and card statements. */
    private const AGGREGATES = [
        'OFX', 'SIGNONMSGSRSV1', 'SONRS', 'STATUS', 'FI',
        'BANKMSGSRSV1', 'STMTTRNRS', 'STMTRS', 'BANKACCTFROM', 'BANKACCTTO', 'BANKTRANLIST', 'STMTTRN',
        'LEDGERBAL', 'AVAILBAL', 'BALLIST', 'BAL', 'PAYEE', 'CURRENCY', 'ORIGCURRENCY',
        'CREDITCARDMSGSRSV1', 'CCSTMTTRNRS', 'CCSTMTRS', 'CCACCTFROM', 'CCACCTTO',
        'INVSTMTMSGSRSV1', 'INVSTMTTRNRS', 'INVSTMTRS', 'INVACCTFROM', 'INVTRANLIST', 'INVPOSLIST', 'INVBAL', 'INVOOLIST',
        'SECLISTMSGSRSV1', 'SECLIST', 'SIGNUPMSGSRSV1', 'ACCTINFOTRNRS', 'ACCTINFORS', 'ACCTINFO', 'BANKACCTINFO', 'CCACCTINFO',
        'STMTENDTRNRS', 'STMTENDRS', 'CCSTMTENDTRNRS', 'CCSTMTENDRS', 'MKTGINFO_AGG', 'IMAGEDATA',
    ];

    /** @var list<string> */
    public array $notes = [];

    /** Parse the text from <OFX> to the end. The returned node is the OFX element. */
    public function parse(string $body): OfxNode
    {
        $root = new OfxNode('#document');
        /** @var list<OfxNode> $stack */
        $stack = [$root];
        $pending = null;
        $unclosed = 0;
        $stray = 0;

        // Comments and processing instructions carry nothing Keep reads. A CDATA
        // section is text: kept, escaped so the reader sees it as a value
        // ("<NAME><![CDATA[BAKER & SONS]]></NAME>"; Keep 0.3, fix A.10).
        $body = (string) preg_replace('/<!--.*?-->|<\?.*?\?>/s', '', $body);
        $body = (string) preg_replace_callback('/<!\[CDATA\[(.*?)\]\]>/s', static fn (array $m): string => htmlspecialchars($m[1], ENT_NOQUOTES | ENT_XML1, 'UTF-8'), $body);
        preg_match_all('/<(\/?)\s*([A-Za-z0-9_.]+)(?:\s[^>]*?)?\s*(\/?)>|([^<]+)/s', $body, $tokens, PREG_SET_ORDER);

        $justOpened = null;

        foreach ($tokens as $token) {
            if (($token[4] ?? '') !== '') {
                if ($justOpened !== null && trim($token[4]) !== '') {
                    // A name Keep knows as a group, used by this file as a value
                    // (some banks write "<PAYEE>name"): read it as a value.
                    array_pop($stack);
                    $pending = $justOpened;
                }

                if ($pending !== null && $pending->value === null && trim($token[4]) !== '') {
                    $pending->value = self::unescape(rtrim($token[4], "\r\n"));
                }

                $justOpened = null;

                continue;
            }

            $justOpened = null;
            $closing = $token[1] === '/';
            $name = strtoupper($token[2]);
            $selfClosing = $token[3] === '/';

            if ($closing) {
                if ($pending !== null && $pending->name === $name) {
                    $pending->value ??= '';
                    $pending = null;

                    continue;
                }

                $pending = null;
                $depth = self::depthOf($stack, $name);

                if ($depth === null) {
                    $stray++;

                    continue;
                }

                $unclosed += count($stack) - 1 - $depth;
                array_splice($stack, $depth);

                continue;
            }

            if ($pending !== null) {
                $pending->value ??= '';
                $pending = null;
            }

            if (in_array($name, self::AGGREGATES, true) && ! $selfClosing) {
                // An aggregate never holds another of its own name: one still
                // open was not closed by the file.
                $depth = self::depthOf($stack, $name);

                if ($depth !== null) {
                    $unclosed += count($stack) - $depth;
                    array_splice($stack, $depth);
                }

                $node = new OfxNode($name);
                $stack[count($stack) - 1]->children[] = $node;
                $stack[] = $node;
                $justOpened = $node;

                continue;
            }

            $node = new OfxNode($name, $selfClosing ? '' : null);
            $stack[count($stack) - 1]->children[] = $node;
            $pending = $selfClosing ? null : $node;
        }

        if (count($stack) > 2) {
            $unclosed += count($stack) - 2;
        }

        if ($unclosed > 0) {
            $this->notes[] = sprintf('The file left %d %s open; Keep closed %s where the next one began.', $unclosed, $unclosed === 1 ? 'group of details' : 'groups of details', $unclosed === 1 ? 'it' : 'them');
        }

        if ($stray > 0) {
            $this->notes[] = sprintf('The file has %d closing %s with nothing to close; Keep ignored %s.', $stray, $stray === 1 ? 'tag' : 'tags', $stray === 1 ? 'it' : 'them');
        }

        return $root->child('OFX') ?? $root;
    }

    /**
     * Where the innermost open element with this name is on the stack, or null.
     *
     * @param  list<OfxNode>  $stack
     */
    private static function depthOf(array $stack, string $name): ?int
    {
        for ($i = count($stack) - 1; $i >= 1; $i--) {
            if ($stack[$i]->name === $name) {
                return $i;
            }
        }

        return null;
    }

    /** XML's and SGML's escapes; anything else is left as written ("PG&E"). */
    private static function unescape(string $text): string
    {
        return (string) preg_replace_callback('/&(amp|lt|gt|quot|apos|nbsp|#\d{1,7}|#x[0-9A-Fa-f]{1,6});/', static function (array $m): string {
            return match (true) {
                $m[1] === 'amp' => '&',
                $m[1] === 'lt' => '<',
                $m[1] === 'gt' => '>',
                $m[1] === 'quot' => '"',
                $m[1] === 'apos' => "'",
                $m[1] === 'nbsp' => ' ',
                str_starts_with($m[1], '#x') => mb_chr((int) hexdec(substr($m[1], 2)), 'UTF-8') ?: $m[0],
                default => mb_chr((int) substr($m[1], 1), 'UTF-8') ?: $m[0],
            };
        }, $text);
    }
}
