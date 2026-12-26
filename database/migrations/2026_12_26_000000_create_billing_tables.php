<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('billing_subscriptions', static function (Blueprint $table): void {
            $table->string('id', 26)->primary();
            $table->string('owner_type');
            $table->string('owner_id', 64);
            $table->string('plan_id', 128);
            $table->bigInteger('price_minor');
            $table->string('currency', 3);
            $table->string('interval', 5);
            $table->integer('interval_count');
            $table->integer('trial_days');
            $table->string('status', 10);
            // Seconds since 1970, in UTC.
            $table->bigInteger('anchor');
            $table->bigInteger('current_period_start');
            $table->bigInteger('current_period_end');
            $table->bigInteger('trial_end')->nullable();
            $table->smallInteger('cancel_at_period_end');
            $table->integer('failed_attempts');
            $table->bigInteger('credit_balance');
            $table->index(['owner_type', 'owner_id']);
            $table->index(['status', 'current_period_end']);
        });
        Schema::create('billing_invoices', static function (Blueprint $table): void {
            $table->string('number', 32)->primary();
            $table->string('subscription_id', 26);
            $table->string('currency', 3);
            $table->text('lines');
            $table->bigInteger('total');
            $table->string('status', 10);
            $table->bigInteger('issued_at');
            $table->bigInteger('next_attempt_at')->nullable();
            $table->foreign('subscription_id')->references('id')->on('billing_subscriptions');
            $table->index(['status', 'next_attempt_at']);
        });
        Schema::create('billing_counters', static function (Blueprint $table): void {
            $table->string('name', 32)->primary();
            $table->bigInteger('value');
        });
        DB::table('billing_counters')->insert(['name' => 'invoice', 'value' => 0]);
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_invoices');
        Schema::dropIfExists('billing_subscriptions');
        Schema::dropIfExists('billing_counters');
    }
};
