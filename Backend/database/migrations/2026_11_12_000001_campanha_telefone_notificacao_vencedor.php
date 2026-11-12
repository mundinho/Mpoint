<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Número que recebe uma SMS sempre que alguém ganha nesta campanha (configurado no painel)
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campanha', function (Blueprint $table) {
            $table->string('telefone_notificacao_vencedor', 20)->nullable()->after('texto_sms_resultado');
        });

        DB::statement("ALTER TABLE sms MODIFY tipo ENUM('otp','vencedor','nao_vencedor','admin_otp','alerta_saldo','notificacao_vencedor') NOT NULL");
    }

    public function down(): void
    {
        DB::table('sms')->where('tipo', 'notificacao_vencedor')->delete();
        DB::statement("ALTER TABLE sms MODIFY tipo ENUM('otp','vencedor','nao_vencedor','admin_otp','alerta_saldo') NOT NULL");

        Schema::table('campanha', function (Blueprint $table) {
            $table->dropColumn('telefone_notificacao_vencedor');
        });
    }
};
