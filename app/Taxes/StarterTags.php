<?php

namespace App\Taxes;

/**
 * The starter list of tax tags (Keep 0.6, plan section A, decision Z3):
 * offered once, on the first visit, as checkboxes with none ticked, under
 * "These are common things people gather for their preparer. Keep doesn't
 * know whether any of them applies to you." The names are a decision, not a
 * fact, and none is a claim about tax law; each can be renamed or retired.
 */
final class StarterTags
{
    /** @return array<string, TagPurpose> name => purpose, in the order offered */
    public static function all(): array
    {
        return [
            'Medical and dental' => TagPurpose::Medical,
            'Charitable giving' => TagPurpose::Charitable,
            'Childcare' => TagPurpose::Other,
            'Education' => TagPurpose::Other,
            'Health savings account contributions' => TagPurpose::Other,
            'Retirement contributions' => TagPurpose::Other,
            'State and local taxes paid' => TagPurpose::Other,
            'Property tax' => TagPurpose::Other,
            'Mortgage interest' => TagPurpose::Other,
            'Home office' => TagPurpose::Other,
            'Work expenses not reimbursed' => TagPurpose::Other,
            'Withholding: federal' => TagPurpose::Withholding,
            'Withholding: state' => TagPurpose::Withholding,
            'Estimated payment: federal' => TagPurpose::EstimatedPayment,
            'Estimated payment: state' => TagPurpose::EstimatedPayment,
        ];
    }
}
