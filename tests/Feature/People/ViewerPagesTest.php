<?php

namespace Tests\Feature\People;

use App\Attachments\AttachmentService;
use App\Models\TaxPackage;
use App\Models\Transaction;
use App\Models\User;
use App\Money\Money;
use App\Taxes\DocumentService;
use App\Taxes\TagPurpose;
use App\Taxes\TagService;
use App\Transactions\SplitLine;
use App\Transactions\SplitService;
use App\Transactions\TransferService;
use DOMElement;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\HouseholdRoles;
use Tests\Support\MakesReceipts;
use Tests\TestCase;

/**
 * What a viewer meets on pages with real rows (Keep 0.7, plan section B): the
 * transaction page, which is a form for everyone else, reads as text with
 * nothing to send; a file is listed and not opened (H5); the year-end package
 * is made without documents and refused with them. Every route's answer is in
 * PermissionsMatrixTest.
 */
class ViewerPagesTest extends TestCase
{
    use MakesReceipts;
    use MakesSmallHouseholds;
    use ParsesHtml;
    use RunsOnEngines;

    /** @var array{dana: User, luis: User, sam: User, elena: User} */
    private array $users;

    protected function setUp(): void
    {
        parent::setUp();
        $this->users = HouseholdRoles::make();
        $this->actingAs($this->users['dana']);
    }

    public function test_the_transaction_page_is_a_form_for_a_member_and_text_for_a_viewer(): void
    {
        $transaction = $this->typed($this->account(), '2026-10-20', '-41.25', 'Corner Pharmacy', $this->starter('Health › Pharmacy'), 'Cough drops');
        $page = route('transactions.edit', $transaction);

        $this->actingAs($this->users['luis'])->get($page)->assertOk()->assertSee('Save changes')->assertSee('Delete this transaction')->assertDontSee('data-read-only', false);

        $html = $this->readByAViewer($transaction);
        foreach (['Test checking', 'October 20, 2026', '$41.25', 'Corner Pharmacy', 'Health › Pharmacy', 'Cough drops', 'By hand', 'Changes to this transaction', 'Dana Moreno'] as $shown) {
            $this->assertStringContainsString($shown, $html);
        }
        $this->assertStringNotContainsString('Delete this transaction', $html);

        $this->put(route('transactions.update', $transaction), ['payee' => 'Someone else'])->assertForbidden();
        $this->delete(route('transactions.destroy', $transaction))->assertForbidden();
        $this->assertSame('Corner Pharmacy', $transaction->refresh()->payee);
    }

    public function test_a_split_a_transfer_and_an_uncategorized_one(): void
    {
        $checking = $this->account();
        $split = $this->typed($checking, '2026-10-20', '-50.00', 'Big Store', $this->starter('Food › Groceries'));
        app(SplitService::class)->split($split, [new SplitLine($this->starter('Food › Groceries')->id, $this->money('-30.00'), null), new SplitLine($this->starter('Health › Pharmacy')->id, $this->money('-20.00'), 'Bandages')]);
        $html = $this->readByAViewer($split);
        foreach (['Food › Groceries', '$30.00', 'Health › Pharmacy', '$20.00', 'Bandages'] as $shown) {
            $this->assertStringContainsString($shown, $html);
        }

        $this->actingAs($this->users['dana']);
        $out = $this->typed($checking, '2026-10-21', '-75.00', 'To savings');
        app(TransferService::class)->markWithNewSide($out, $this->account('Test savings'));
        $html = $this->readByAViewer($out->refresh());
        $this->assertStringContainsString('A transfer to Test savings', $html);
        $this->assertStringContainsString('a transfer takes no category', $html);

        $this->actingAs($this->users['dana']);
        $this->assertStringContainsString('Needs a category', $this->readByAViewer($this->typed($checking, '2026-10-22', '-5.00', 'Kiosk')));
    }

    public function test_a_viewer_sees_that_a_file_is_there_and_cant_open_it(): void
    {
        $transaction = $this->typed($this->account(), '2026-10-20', '-41.25', 'Corner Pharmacy');
        $file = app(AttachmentService::class)->add($transaction, 'warranty.pdf', $this->receiptPdf());
        $open = route('transactions.attachments.show', [$transaction, $file]);

        $this->actingAs($this->users['luis'])->get($open)->assertOk();
        $html = $this->readByAViewer($transaction);
        $this->assertStringContainsString('warranty.pdf', $html);
        $this->assertStringNotContainsString($open, $html);
        $this->get($open)->assertForbidden();
    }

    public function test_a_viewer_makes_the_package_without_documents_only(): void
    {
        $gift = $this->typed($this->account(), '2026-10-20', '-100.00', 'River Food Bank');
        $tags = app(TagService::class);
        $tag = $tags->usable()->first() ?? $tags->add('Charitable gifts', TagPurpose::Charitable);
        $tags->choose($gift, [$tag->id]);
        app(DocumentService::class)->add(['tax_year' => 2026, 'title' => 'Gift letter', 'kind' => 'receipt', 'from' => null, 'received_on' => '2026-12-01', 'note' => null], 'letter.pdf', $this->receiptPdf());
        $document = route('taxes.documents.open', 1);

        $this->get(route('taxes.package', ['year' => 2026]))->assertOk()->assertSee('name="documents"', false);

        $this->actingAs($this->users['sam']);
        $this->get(route('taxes.package', ['year' => 2026]))->assertOk()->assertDontSee('name="documents"', false)->assertSee('Make the package');
        $this->get(route('taxes.documents', ['year' => 2026]))->assertOk()->assertSee('Gift letter');
        $this->get($document)->assertForbidden();

        $this->post(route('taxes.package.make'), ['year' => 2026, 'sections' => ['medical'], 'documents' => '1'])->assertForbidden();
        $this->post(route('taxes.package.make'), ['year' => 2026, 'sections' => ['medical'], 'documents' => 'yes'])->assertForbidden();
        $this->assertSame(0, TaxPackage::query()->count());
        $this->post(route('taxes.package.make'), ['year' => 2026, 'sections' => ['medical']])->assertOk()->assertHeader('Content-Type', 'application/zip');
        $this->assertSame($this->users['sam']->id, (int) TaxPackage::query()->sole()->made_by);
    }

    /** The page as Sam reads it: nothing in its main part to type in, send, or follow to a change. */
    private function readByAViewer(Transaction $transaction): string
    {
        $response = $this->actingAs($this->users['sam'])->get(route('transactions.edit', $transaction))->assertOk()->assertSee('data-read-only', false);
        $xpath = $this->xpath($this->htmlDocument((string) $response->getContent()));

        $this->assertSame(0, $xpath->query('//main//form | //main//input | //main//select | //main//button | //main//textarea')->length);

        /** @var DOMElement $link */
        foreach ($xpath->query('//main//a[@href]') as $link) {
            $href = $link->getAttribute('href');
            if (str_starts_with($href, url('/').'/')) {
                $this->assertNotSame(403, $this->get($href)->getStatusCode(), "A link to a page a viewer is refused: {$href}");
            }
        }

        return html_entity_decode((string) $response->getContent(), ENT_QUOTES | ENT_HTML5);
    }

    private function money(string $amount): Money
    {
        return Money::of($amount);
    }
}
