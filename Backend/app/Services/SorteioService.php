<?php

namespace App\Services;

use App\Models\Campanha;
use App\Models\Participacao;
use App\Models\Quadrado;
use App\Models\Usuario;
use Illuminate\Support\Facades\DB;

class SorteioService
{
    public function __construct(
        private MozSmsService $smsService,
        private AuditoriaService $auditoria
    ) {
    }

    public function abrirQuadrado(Campanha $campanha, Usuario $usuario, int $numero): Participacao
    {
        $participacao = DB::transaction(function () use ($campanha, $usuario, $numero) {
            $usuarioBloqueado = Usuario::where('id', $usuario->id)->lockForUpdate()->first();

            $tentativasUsadas = Participacao::where('campanha_id', $campanha->id)->where('usuario_id', $usuario->id)->count();
            $tentativasPermitidas = 1 + $usuarioBloqueado->tentativas_extra;

            if ($tentativasUsadas >= $tentativasPermitidas) {
                throw new \RuntimeException('Este participante já esgotou as suas tentativas neste ciclo.');
            }

            $quadrado = Quadrado::where('campanha_id', $campanha->id)
                ->where('numero', $numero)
                ->lockForUpdate()
                ->first();

            if (!$quadrado) {
                throw new \RuntimeException('Número inválido.');
            }

            if ($quadrado->estado !== 'disponivel') {
                throw new \RuntimeException('Este número já foi aberto.');
            }

            $quadrado->update([
                'estado' => 'aberto',
                'aberto_por' => $usuario->id,
                'aberto_em' => now(),
            ]);

            $resultado = $quadrado->premio_id === null ? 'nao_vencedor' : 'vencedor';

            return Participacao::create([
                'campanha_id' => $campanha->id,
                'usuario_id' => $usuario->id,
                'quadrado_id' => $quadrado->id,
                'numero' => $numero,
                'resultado' => $resultado,
                'premio_id' => $quadrado->premio_id,
            ]);
        });

        $this->auditoria->registrar(
            'Participacao',
            'sorteio_abrir',
            true,
            "Usuario {$usuario->id} abriu o número {$numero} na campanha {$campanha->id}: {$participacao->resultado}"
        );

        if ($campanha->sms_resultado_ativo) {
            try {
                if ($campanha->texto_sms_resultado) {
                    $this->smsService->enviar($usuario, $participacao->resultado, $campanha->texto_sms_resultado);
                } elseif ($participacao->resultado === 'vencedor') {
                    $premio = $participacao->premio;
                    $this->smsService->enviar($usuario, 'vencedor', "Parabéns 🎉 você ganhou {$premio->nome}.");
                } else {
                    $this->smsService->enviar($usuario, 'nao_vencedor', 'Que pena☹️Não foi desta.');
                }
            } catch (\RuntimeException $e) {
                report($e);
            }
        }

        if ($participacao->resultado === 'vencedor') {
            $this->avisarVencedor($campanha, $usuario, $participacao);
        }

        return $participacao;
    }

    /**
     * Avisa o número configurado na campanha de que alguém ganhou
     * (independente da SMS de resultado ao participante).
     */
    private function avisarVencedor(Campanha $campanha, Usuario $usuario, Participacao $participacao): void
    {
        $destino = $campanha->telefone_notificacao_vencedor;

        if (!$destino) {
            return;
        }

        $nomeCampanha = trim(str_replace('_', ' ', (string) $campanha->nome)) ?: "Campanha {$campanha->id}";
        $premio = $participacao->premio?->nome ?? 'um prémio';
        $telefone = preg_replace('/^258/', '', (string) $usuario->telefone);

        try {
            $this->smsService->enviarParaNumero(
                $destino,
                'notificacao_vencedor',
                "MPoints · {$nomeCampanha}: {$usuario->nome} ({$telefone}) ganhou {$premio} com o número {$participacao->numero}."
            );
        } catch (\RuntimeException $e) {
            report($e);
        }
    }
}
