<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rozšírenie projektu o funkcie tímovej komunikačnej platformy:
 * zodpovedný operátor, podpis schránky, nastavenia notifikácií,
 * zastavenie automatizácie po odpovedi a fulltextové vyhľadávanie.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->foreignId('assigned_user_id')
                ->nullable()
                ->after('organization_id')
                ->constrained('users')
                ->nullOnDelete();
        });

        Schema::table('mailboxes', function (Blueprint $table) {
            $table->text('signature')->nullable()->after('from_name');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->json('inbox_notifications')->nullable()->after('last_login_at');
        });

        Schema::table('mailing_campaigns', function (Blueprint $table) {
            $table->boolean('stop_on_reply')->default(false)->after('quote_event');
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            Schema::table('conversation_messages', function (Blueprint $table) {
                $table->fullText(['subject', 'body_text'], 'conversation_messages_fulltext');
            });
        }
    }

    public function down(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            Schema::table('conversation_messages', function (Blueprint $table) {
                $table->dropFullText('conversation_messages_fulltext');
            });
        }

        Schema::table('mailing_campaigns', function (Blueprint $table) {
            $table->dropColumn('stop_on_reply');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('inbox_notifications');
        });

        Schema::table('mailboxes', function (Blueprint $table) {
            $table->dropColumn('signature');
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('assigned_user_id');
        });
    }
};
