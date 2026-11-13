<?php

namespace Tests\Feature\Fixes;

use App\Models\Transaction;
use App\Models\TransactionSplit;
use DOMElement;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Keep 0.3, fix A.4: Enter in a field of the split form saves it. A browser
 * sends a form on Enter with its default button, the first submit button in
 * the form; that was line 1's "Remove". It must hold without the page script.
 */
class SplitFormEnterTest extends TestCase
{
    use MakesSmallHouseholds;
    use ParsesHtml;
    use RunsOnEngines;

    public function test_the_split_forms_default_button_saves(): void
    {
        $groceries = $this->starter('Food › Groceries');
        $costco = $this->typed($this->account(), '2026-03-04', '-213.58', 'Costco', $groceries);

        foreach ([route('transactions.split', $costco), route('transactions.split', [$costco, 'rows' => 3])] as $page) {
            $default = $this->defaultButton($this->get($page)->assertOk()->getContent(), route('transactions.update', $costco));

            $this->assertNotNull($default, 'The split form has no submit button.');
            $this->assertSame('', $default->getAttribute('name'), 'The split form\'s default button is "'.trim($default->textContent).'", which Enter in any field would press.');
        }
    }

    public function test_a_split_already_made_saves_on_enter_too(): void
    {
        $groceries = $this->starter('Food › Groceries');
        $household = $this->starter('Shopping › Household');
        $costco = $this->typed($this->account(), '2026-03-04', '-213.58', 'Costco', $groceries);
        $this->put(route('transactions.update', $costco), $this->form($costco, [[$groceries->id, '168.59'], [$household->id, '44.99']]))->assertRedirect(route('transactions.edit', $costco));

        $default = $this->defaultButton($this->get(route('transactions.edit', $costco))->getContent(), route('transactions.update', $costco));
        $this->assertSame('', $default->getAttribute('name'));

        // What Enter sends: the fields, with no "line_action". The lines are saved as typed.
        $this->put(route('transactions.update', $costco), $this->form($costco, [[$groceries->id, '160.00'], [$household->id, '53.58']]))->assertRedirect(route('transactions.edit', $costco));
        $this->assertSame([-16000, -5358], TransactionSplit::query()->where('transaction_id', $costco->id)->orderBy('position')->pluck('amount_minor')->all());
    }

    /** The first submit button whose form is the one sent to $action, in tree order. */
    private function defaultButton(string $html, string $action): ?DOMElement
    {
        $xpath = $this->xpath($this->htmlDocument($html));
        $form = $xpath->query('//form[@action="'.$action.'"]')->item(0);
        $this->assertInstanceOf(DOMElement::class, $form);
        $id = $form->getAttribute('id');

        foreach ($xpath->query('//button[not(@type) or @type="submit"] | //input[@type="submit" or @type="image"]') as $button) {
            /** @var DOMElement $button */
            $owner = $button->hasAttribute('form') ? $button->getAttribute('form') : null;
            $inside = false;

            for ($node = $button->parentNode; $node !== null; $node = $node->parentNode) {
                if ($node->isSameNode($form)) {
                    $inside = true;

                    break;
                }
            }

            if (($owner === null && $inside) || ($owner !== null && $id !== '' && $owner === $id)) {
                return $button;
            }
        }

        return null;
    }

    /** @param list<array{0: int, 1: string}> $lines */
    private function form(Transaction $transaction, array $lines): array
    {
        return [
            'account' => $transaction->account_id,
            'date' => $transaction->date->format('Y-m-d'),
            'direction' => 'out',
            'amount' => '213.58',
            'payee' => $transaction->payee,
            'memo' => '',
            'lines' => array_map(fn (array $l): array => ['category' => $l[0], 'amount' => $l[1], 'memo' => ''], $lines),
        ];
    }
}
