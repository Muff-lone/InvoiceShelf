<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            if (! Schema::hasColumn('users', 'two_factor_secret')) {
                $table->text('two_factor_secret')->nullable()->after('password');
            }
            if (! Schema::hasColumn('users', 'two_factor_recovery_codes')) {
                $table->text('two_factor_recovery_codes')->nullable()->after('two_factor_secret');
            }
            if (! Schema::hasColumn('users', 'two_factor_confirmed_at')) {
                $table->timestamp('two_factor_confirmed_at')->nullable()->after('two_factor_recovery_codes');
            }
            if (! Schema::hasColumn('users', 'two_factor_last_used_timestep')) {
                $table->unsignedBigInteger('two_factor_last_used_timestep')->nullable()->after('two_factor_confirmed_at');
            }
        });

        if (! Schema::hasTable('webauthn_credentials')) {
            Schema::create('webauthn_credentials', function (Blueprint $table): void {
                $table->increments('id');
                $table->unsignedInteger('user_id')->index();
                $table->string('name', 100);
                $table->string('credential_id', 512)->unique();
                $table->text('public_key');
                $table->smallInteger('algorithm');
                $table->unsignedBigInteger('sign_count')->default(0);
                $table->string('aaguid', 64)->nullable();
                $table->json('transports')->nullable();
                $table->timestamp('last_used_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('webauthn_credentials');

        Schema::table('users', function (Blueprint $table): void {
            foreach ([
                'two_factor_last_used_timestep',
                'two_factor_confirmed_at',
                'two_factor_recovery_codes',
                'two_factor_secret',
            ] as $column) {
                if (Schema::hasColumn('users', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
