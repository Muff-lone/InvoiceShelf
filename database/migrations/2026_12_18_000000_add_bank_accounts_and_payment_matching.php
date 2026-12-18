<?php

use App\Support\CzechIban;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('company_bank_accounts')) {
            Schema::create('company_bank_accounts', function (Blueprint $table): void {
                $table->increments('id');
                $table->unsignedInteger('company_id')->index();
                $table->unsignedInteger('currency_id')->nullable()->index();
                $table->string('label', 100)->nullable();
                $table->string('bank_name', 255)->nullable();
                $table->string('account_holder', 255)->nullable();
                $table->string('account_prefix', 20)->nullable();
                $table->string('account_number', 50)->nullable();
                $table->string('bank_code', 20)->nullable();
                $table->string('iban', 64)->nullable();
                $table->string('bic', 32)->nullable();
                $table->string('qr_mode', 16)->default('auto');
                $table->boolean('is_default')->default(false);
                $table->boolean('is_active')->default(true);
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->text('fio_api_token')->nullable();
                $table->timestamp('fio_last_sync_at')->nullable();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('companies') && ! Schema::hasColumn('companies', 'vat_regime')) {
            Schema::table('companies', function (Blueprint $table): void {
                $table->string('vat_regime', 32)->default('vat_payer')->after('vat_payer');
            });

            DB::table('companies')
                ->where('vat_payer', false)
                ->update(['vat_regime' => 'non_vat_payer']);
        }

        if (Schema::hasTable('companies') && Schema::hasTable('company_bank_accounts')) {
            $companies = DB::table('companies')->get();

            foreach ($companies as $company) {
                $hasBankDetails = ! empty($company->bank_iban)
                    || ! empty($company->bank_account_number)
                    || ! empty($company->bank_name);

                if (! $hasBankDetails) {
                    continue;
                }

                $alreadyMigrated = DB::table('company_bank_accounts')
                    ->where('company_id', $company->id)
                    ->exists();

                if ($alreadyMigrated) {
                    continue;
                }

                $currencySetting = Schema::hasTable('company_settings')
                    ? DB::table('company_settings')
                        ->where('company_id', $company->id)
                        ->where('option', 'currency')
                        ->value('value')
                    : null;

                $currencyId = is_numeric($currencySetting) ? (int) $currencySetting : null;
                $currencyCode = ($currencyId && Schema::hasTable('currencies'))
                    ? DB::table('currencies')->where('id', $currencyId)->value('code')
                    : null;

                $iban = CzechIban::normalize($company->bank_iban ?? null)
                    ?? CzechIban::fromCzechAccount(
                        $company->bank_account_number ?? null,
                        $company->bank_code ?? null,
                        $company->bank_account_prefix ?? null,
                    );

                DB::table('company_bank_accounts')->insert([
                    'company_id' => $company->id,
                    'currency_id' => $currencyId,
                    'label' => $currencyCode ? sprintf('Účet (%s)', $currencyCode) : ($company->bank_name ?: 'Hlavní účet'),
                    'bank_name' => $company->bank_name ?? null,
                    'account_holder' => $company->bank_account_holder ?? null,
                    'account_prefix' => $company->bank_account_prefix ?? null,
                    'account_number' => $company->bank_account_number ?? null,
                    'bank_code' => $company->bank_code ?? null,
                    'iban' => $iban,
                    'bic' => $company->bank_bic ?? null,
                    'qr_mode' => 'auto',
                    'is_default' => true,
                    'is_active' => true,
                    'sort_order' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        if (Schema::hasTable('invoices')) {
            Schema::table('invoices', function (Blueprint $table): void {
                if (! Schema::hasColumn('invoices', 'company_bank_account_id')) {
                    $table->unsignedInteger('company_bank_account_id')->nullable()->index();
                }
                if (! Schema::hasColumn('invoices', 'bank_account_snapshot')) {
                    $table->json('bank_account_snapshot')->nullable();
                }
                if (! Schema::hasColumn('invoices', 'vat_regime')) {
                    $table->string('vat_regime', 40)->nullable();
                }
                if (! Schema::hasColumn('invoices', 'vat_clause_text')) {
                    $table->text('vat_clause_text')->nullable();
                }
            });
        }

        if (Schema::hasTable('recurring_invoices')) {
            Schema::table('recurring_invoices', function (Blueprint $table): void {
                if (! Schema::hasColumn('recurring_invoices', 'company_bank_account_id')) {
                    $table->unsignedInteger('company_bank_account_id')->nullable()->index();
                }
                if (! Schema::hasColumn('recurring_invoices', 'payment_method')) {
                    $table->string('payment_method', 100)->nullable();
                }
                if (! Schema::hasColumn('recurring_invoices', 'vat_regime')) {
                    $table->string('vat_regime', 40)->nullable();
                }
            });
        }

        if (Schema::hasTable('customer_payments')) {
            Schema::table('customer_payments', function (Blueprint $table): void {
                if (! Schema::hasColumn('customer_payments', 'company_bank_account_id')) {
                    $table->unsignedInteger('company_bank_account_id')->nullable()->index();
                }
                if (! Schema::hasColumn('customer_payments', 'variable_symbol')) {
                    $table->string('variable_symbol', 20)->nullable()->index();
                }
                if (! Schema::hasColumn('customer_payments', 'constant_symbol')) {
                    $table->string('constant_symbol', 10)->nullable();
                }
                if (! Schema::hasColumn('customer_payments', 'specific_symbol')) {
                    $table->string('specific_symbol', 20)->nullable();
                }
                if (! Schema::hasColumn('customer_payments', 'bank_transaction_id')) {
                    $table->unsignedInteger('bank_transaction_id')->nullable()->index();
                }
                if (! Schema::hasColumn('customer_payments', 'exchange_difference_minor')) {
                    $table->bigInteger('exchange_difference_minor')->default(0);
                }
            });
        }

        if (! Schema::hasTable('bank_transactions')) {
            Schema::create('bank_transactions', function (Blueprint $table): void {
                $table->increments('id');
                $table->unsignedInteger('company_id')->index();
                $table->unsignedInteger('company_bank_account_id')->nullable()->index();
                $table->string('external_id', 128)->index();
                $table->string('source', 24)->default('csv');
                $table->date('booking_date');
                $table->string('direction', 10)->default('credit');
                $table->bigInteger('amount');
                $table->unsignedInteger('currency_id')->index();
                $table->string('currency_code', 10)->nullable();
                $table->string('variable_symbol', 20)->nullable()->index();
                $table->string('constant_symbol', 10)->nullable();
                $table->string('specific_symbol', 20)->nullable();
                $table->string('counter_account', 64)->nullable();
                $table->string('counter_iban', 64)->nullable();
                $table->string('counter_name', 255)->nullable();
                $table->text('message')->nullable();
                $table->string('match_status', 24)->default('pending');
                $table->unsignedInteger('payment_id')->nullable()->index();
                $table->timestamp('matched_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_transactions');

        if (Schema::hasTable('customer_payments')) {
            Schema::table('customer_payments', function (Blueprint $table): void {
                $columns = array_filter([
                    'company_bank_account_id',
                    'variable_symbol',
                    'constant_symbol',
                    'specific_symbol',
                    'bank_transaction_id',
                    'exchange_difference_minor',
                ], fn (string $col) => Schema::hasColumn('customer_payments', $col));

                if ($columns !== []) {
                    $table->dropColumn($columns);
                }
            });
        }

        if (Schema::hasTable('recurring_invoices')) {
            Schema::table('recurring_invoices', function (Blueprint $table): void {
                $columns = array_filter([
                    'company_bank_account_id',
                    'payment_method',
                    'vat_regime',
                ], fn (string $col) => Schema::hasColumn('recurring_invoices', $col));

                if ($columns !== []) {
                    $table->dropColumn($columns);
                }
            });
        }

        if (Schema::hasTable('invoices')) {
            Schema::table('invoices', function (Blueprint $table): void {
                $columns = array_filter([
                    'company_bank_account_id',
                    'bank_account_snapshot',
                    'vat_regime',
                    'vat_clause_text',
                ], fn (string $col) => Schema::hasColumn('invoices', $col));

                if ($columns !== []) {
                    $table->dropColumn($columns);
                }
            });
        }

        if (Schema::hasTable('companies') && Schema::hasColumn('companies', 'vat_regime')) {
            Schema::table('companies', function (Blueprint $table): void {
                $table->dropColumn('vat_regime');
            });
        }

        Schema::dropIfExists('company_bank_accounts');
    }
};
