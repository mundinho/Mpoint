<?php

namespace App\Console\Commands;

use App\Models\Sms;
use App\Models\Usuario;
use App\Services\MozSmsService;
use Illuminate\Console\Command;

/**
 * Envia uma SMS de convite a todos os que já participaram nas campanhas indicadas
 * (ex.: depois de reiniciar uma campanha). Um envio por número de telefone.
 *
 * Por omissão só mostra quem iria receber; com --enviar envia de facto.
 * Pode correr de novo sem repetir: salta quem já recebeu a mesma mensagem com sucesso.
 */
class CampanhasConvidar extends Command
{
    protected $signature = 'campanhas:convidar
        {campanhas* : Ids das campanhas (ciclos) cujos participantes recebem a SMS}
        {--mensagem= : Texto da SMS}
        {--enviar : Envia de facto (sem isto só lista)}';

    protected $description = 'SMS de convite para quem já participou numa campanha';

    public function handle(MozSmsService $sms): int
    {
        $mensagem = trim((string) $this->option('mensagem'));
        $ids = array_map('intval', $this->argument('campanhas'));

        if ($mensagem === '' || mb_strlen($mensagem) > 480) {
            $this->error('Indique --mensagem (até 480 caracteres).');
            return self::FAILURE;
        }

        // Um destinatário por telefone (a mesma pessoa pode ter jogado em vários ciclos)
        $destinatarios = Usuario::whereHas('participacoes', fn ($q) => $q->whereIn('campanha_id', $ids))
            ->orderBy('id')
            ->get()
            ->unique('telefone')
            ->values();

        $jaEnviados = Sms::where('tipo', 'convite')
            ->where('estado', 'enviado')
            ->where('mesnagem', $mensagem)
            ->whereIn('usuario_id', $destinatarios->pluck('id'))
            ->pluck('usuario_id')
            ->all();

        $porEnviar = $destinatarios->reject(fn (Usuario $u) => in_array($u->id, $jaEnviados, true))->values();

        $this->info("Campanhas: " . implode(', ', $ids));
        $this->info("Destinatários: {$destinatarios->count()} (já receberam: " . count($jaEnviados) . ", por enviar: {$porEnviar->count()})");
        $this->line("Mensagem (" . mb_strlen($mensagem) . " caracteres): {$mensagem}");

        if (!$this->option('enviar')) {
            $this->warn('Simulação: nada foi enviado. Use --enviar para enviar.');
            return self::SUCCESS;
        }

        $enviados = 0;
        $falhados = 0;

        foreach ($porEnviar as $usuario) {
            try {
                $sms->enviar($usuario, 'convite', $mensagem);
                $enviados++;
            } catch (\RuntimeException $e) {
                $falhados++;
                $this->warn("Falhou {$usuario->id}: {$e->getMessage()}");

                // Sem saldo não vale a pena continuar
                if (str_contains(strtolower($e->getMessage()), 'balance')) {
                    $this->error('Saldo de SMS insuficiente — envio interrompido.');
                    break;
                }
            }

            usleep(250000);
        }

        $this->info("Enviadas: {$enviados} · Falhadas: {$falhados}");

        return $falhados > 0 ? self::FAILURE : self::SUCCESS;
    }
}
