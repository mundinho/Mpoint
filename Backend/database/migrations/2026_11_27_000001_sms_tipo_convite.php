<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// SMS de convite enviada a quem já participou (campanhas:convidar)
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE sms MODIFY tipo ENUM('otp','vencedor','nao_vencedor','admin_otp','alerta_saldo','notificacao_vencedor','convite') NOT NULL");
    }

    public function down(): void
    {
        DB::table('sms')->where('tipo', 'convite')->delete();
        DB::statement("ALTER TABLE sms MODIFY tipo ENUM('otp','vencedor','nao_vencedor','admin_otp','alerta_saldo','notificacao_vencedor') NOT NULL");
    }
};
