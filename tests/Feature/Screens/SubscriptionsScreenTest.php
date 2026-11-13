<?php

namespace Tests\Feature\Screens;

use DOMElement;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\LoadsTheSample;
use Tests\TestCase;

/**
 * Spending › Subscriptions in Keep 0.3 (the design critique; mockup
 * subscriptions, WM23): the name is the row's strongest text with the payee
 * Keep matches under it, every column has a heading, and the notes (a price
 * that went up, not seen yet, marked to review) are sentence-case text with
 * a small mark, not boxes.
 */
class SubscriptionsScreenTest extends TestCase
{
    use LoadsTheSample;
    use ParsesHtml;
    use RunsOnEngines;

    public function test_names_lead_and_notes_are_plain_text(): void
    {
        $this->loadTheSample();

        $x = $this->xpath($this->htmlDocument($this->get(route('subscriptions'))->assertOk()->getContent()));
        $table = $x->query('//table[contains(@class, "subs-table")]')->item(0);
        $this->assertNotNull($table);
        $this->assertSame(['Name', 'How often', 'Amount', 'A month', 'A year', 'Next', 'Notes'], array_map(static fn (DOMElement $th): string => trim($th->textContent), iterator_to_array($x->query('.//thead//th', $table))));

        $spotify = $x->query('.//tbody/tr[.//*[contains(@class, "sub-name")][normalize-space()="Spotify"]]', $table)->item(0);
        $this->assertNotNull($spotify);
        $this->assertSame(1, $x->query('.//th[@scope="row"]//*[contains(@class, "sub-payee")]', $spotify)->length);
        $this->assertSame('Price went up Jul 8, $10.99 to $11.99', trim($x->query('.//*[contains(@class, "note-text") and contains(@class, "is-warning")]', $spotify)->item(0)->textContent));

        $ymca = $x->query('.//tbody/tr[.//*[contains(@class, "sub-name")][normalize-space()="Riverside YMCA"]]', $table)->item(0);
        $notes = array_map(static fn (DOMElement $n): string => trim($n->textContent), iterator_to_array($x->query('.//*[contains(@class, "note-text")]', $ymca)));
        $this->assertSame(['Not seen yet: expected Oct 20', 'Marked to review'], $notes);

        // No boxes in the table: the notes are text.
        $this->assertSame(0, $x->query('.//*[contains(@class, "status")]', $table)->length);
    }
}
