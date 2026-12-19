<?php

declare(strict_types=1);

namespace Erp\Http\Fiscal;

use Erp\Core\Controller;
use Erp\Core\Request;
use Erp\Core\Response;
use Erp\Core\ValidationException;
use Erp\Domain\Fiscal\Certificado;
use Erp\Domain\Fiscal\Campo;
use Erp\Domain\Fiscal\Configuracao;
use Erp\Domain\Fiscal\Rejeicoes;
use Erp\Platform\Historico;

/** Fiscal › Configurações: emitente, numeração/ambiente/transmissão e certificado A1. */
final class ConfiguracoesController extends Controller
{
    public function index(Request $req): Response
    {
        $emit = Configuracao::emitente();
        return $this->view('fiscal/configuracoes', [
            'title' => 'Configurações fiscais', 'cfg' => Configuracao::dados(), 'emit' => $emit,
            'pendencias' => Configuracao::pendenciasEmitente($emit), 'certificado' => Certificado::info(),
            'simulaveis' => Rejeicoes::simulaveis(), 'historico' => Historico::de('configuracoes', 'fiscal_certificado', 20),
        ]);
    }

    public function salvar(Request $req): Response
    {
        // Ligar a produção: grava antes a transmissão/numeração da tela (a troca exige transmissão real).
        // Voltar à homologação: troca antes (a SEFAZ simulada só é aceita fora da produção).
        $ambiente = $req->int('ambiente');
        $troca = $ambiente !== Configuracao::ambiente() && in_array($ambiente, [1, 2], true);
        if ($troca && $ambiente === 2) {
            Configuracao::alterarAmbiente(2, '');
        }
        Configuracao::salvar($req->post);
        if ($troca && $ambiente === 1) {
            Configuracao::alterarAmbiente(1, $req->str('confirmacao'));
            $this->flash('success', 'Emissão em PRODUÇÃO ligada: as próximas notas têm validade fiscal.');
            return $this->redirect('/fiscal/configuracoes#numeracao');
        }
        $this->flash('success', 'Configurações fiscais salvas.');
        return $this->redirect('/fiscal/configuracoes#numeracao');
    }

    public function emitente(Request $req): Response
    {
        $versao = $req->int('versao');
        Configuracao::salvarEmitente($req->post, $versao > 0 ? $versao : null);
        $this->flash('success', 'Dados do emitente salvos.');
        return $this->redirect('/fiscal/configuracoes#emitente');
    }

    public function certificado(Request $req): Response
    {
        $arq = $req->files['certificado'] ?? null;
        if (!is_array($arq) || ($arq['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            throw Campo::erro('certificado', 'Escolha o arquivo do certificado A1 (.pfx ou .p12).');
        }
        $info = Certificado::instalarUpload($arq, $req->str('senha'));
        $this->flash('success', 'Certificado de ' . $info['titular'] . ' instalado. Válido até ' . date('d/m/Y', (int) strtotime($info['valido_ate'])) . '.');
        return $this->redirect('/fiscal/configuracoes#certificado');
    }

    public function removerCertificado(Request $req): Response
    {
        Certificado::remover($req->str('motivo'));
        $this->flash('success', 'Certificado removido. As próximas notas ficam prontas para transmitir até instalar um novo.');
        return $this->redirect('/fiscal/configuracoes#certificado');
    }
}
