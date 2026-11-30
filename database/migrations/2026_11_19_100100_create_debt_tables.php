<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The debt payoff planner (Keep 0.4, plan decisions X10 to X13).
 *
 * Rates are whole thousandths of a percent, so 22.99% is 22990 and every
 * engine stores them exactly; money is whole cents in "_minor" columns.
 *
 * - debt_terms: a loan's or a card's terms, typed once: the annual rate, how
 *   interest is worked (monthly, daily or none), an optional promotional rate
 *   and the last day it applies, whether the rate can change, the minimum
 *   payment (fixed, percent, or percent_plus_interest, with its amount or its
 *   percentage and floor) and the due day.
 * - debt_plans: a plan's start date, order (snowball, avalanche or custom),
 *   extra amount and the monthly payment fixed at its start; active or
 *   archived (a plan started again is kept, read-only).
 * - debt_plan_debts: each debt in a plan, its place in the order, its balance
 *   at the end of the start date (owed, as a plus number) and a copy of its
 *   terms at the start, so the plan's schedule never changes afterwards.
 *
 * The schedules themselves are worked out each time (App\Plan\Debt\Schedule)
 * and never stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('debt_terms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->unique()->constrained()->cascadeOnDelete();
            $this->terms($table);
            $table->timestamps();
        });

        Schema::create('debt_plans', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            // snowball, avalanche or custom.
            $table->string('strategy', 10);
            $table->bigInteger('extra_minor')->default(0);
            // Month 1's minimums plus the extra amount, fixed for the life of the plan.
            $table->bigInteger('budget_minor');
            $table->date('starts_on');
            // active or archived.
            $table->string('status', 10)->default('active');
            $table->timestamps();

            $table->index('status');
        });

        Schema::create('debt_plan_debts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('debt_plan_id')->constrained()->cascadeOnDelete();
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('position');
            // The balance owed at the end of the plan's start date, as a plus number.
            $table->bigInteger('start_balance_minor');
            // The debt's terms as they were at the start.
            $this->terms($table);
            $table->timestamps();

            $table->unique(['debt_plan_id', 'account_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('debt_plan_debts');
        Schema::dropIfExists('debt_plans');
        Schema::dropIfExists('debt_terms');
    }

    /** The terms' columns, the same in debt_terms and in a plan's copy. */
    private function terms(Blueprint $table): void
    {
        // The annual percentage rate in thousandths of a percent (22.99% is 22990).
        $table->unsignedInteger('apr_milli')->default(0);
        // monthly, daily or none.
        $table->string('interest_method', 10);
        // A promotional rate and the last day it applies; both empty when there is none.
        $table->unsignedInteger('promo_apr_milli')->nullable();
        $table->date('promo_until')->nullable();
        // "This rate can change": the schedule assumes it stays the same, and says so.
        $table->boolean('rate_can_change')->default(false);
        // fixed, percent or percent_plus_interest.
        $table->string('minimum_rule', 24);
        // fixed: the amount. percent and percent_plus_interest: the percentage
        // (thousandths of a percent) and the floor.
        $table->bigInteger('minimum_minor')->nullable();
        $table->unsignedInteger('minimum_percent_milli')->nullable();
        $table->bigInteger('minimum_floor_minor')->nullable();
        // 1 to 31; a short month uses its last day.
        $table->unsignedTinyInteger('due_day')->nullable();
    }
};
