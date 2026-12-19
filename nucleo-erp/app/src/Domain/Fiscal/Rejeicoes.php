<?php

declare(strict_types=1);

namespace Erp\Domain\Fiscal;

/**
 * Códigos de situação da SEFAZ (cStat) traduzidos para o que o usuário precisa fazer.
 * Cada entrada: [texto oficial, explicação em linguagem de negócio, o que fazer, onde corrigir].
 * Onde corrigir: emitente | certificado | destinatario | produto | configuracao | venda | numeracao | sefaz | null.
 */
final class Rejeicoes
{
    private const MAPA = [
        100 => ['Autorizado o uso da NF-e', 'Nota autorizada pela SEFAZ.', '', null],
        102 => ['Inutilização de número homologado', 'A SEFAZ registrou a inutilização da faixa.', '', null],
        135 => ['Evento registrado e vinculado a NF-e', 'O evento foi aceito pela SEFAZ.', '', null],
        222 => ['Protocolo de Autorização de Uso difere do cadastrado', 'O protocolo informado no cancelamento não é o da autorização desta nota.', 'Consulte a nota na SEFAZ para atualizar o protocolo e tente cancelar de novo.', 'sefaz'],
        241 => ['Um número da faixa já foi utilizado', 'Há nota autorizada, cancelada ou denegada dentro da faixa pedida.', 'Inutilize só os números que nunca foram autorizados.', 'numeracao'],
        256 => ['Uma NF-e da faixa já está inutilizada na Base de dados da SEFAZ', 'Parte da faixa já foi inutilizada antes.', 'Ajuste a faixa para os números ainda não inutilizados.', 'numeracao'],
        501 => ['Prazo de cancelamento superior ao previsto na Legislação', 'Passou o prazo de 24 horas para cancelar.', 'Emita uma nota de entrada (devolução) ou, se o erro não mexe em valores, uma carta de correção. Fale com o contador.', null],
        573 => ['Duplicidade de Evento', 'Esta nota já foi cancelada.', 'Nada a fazer: confira a situação na ficha da nota.', null],
        580 => ['O evento exige uma NF-e autorizada', 'A nota está cancelada e não aceita carta de correção.', 'Carta de correção só vale para nota autorizada.', null],
        594 => ['O número de sequência do evento informado é maior que o permitido', 'A sequência da carta de correção pulou um número.', 'Recarregue a página e envie a carta de novo.', 'sefaz'],
        108 => ['Serviço Paralisado Momentaneamente (curto prazo)', 'A SEFAZ está fora do ar por alguns minutos.', 'Aguarde alguns minutos e clique em "Transmitir novamente". A nota continua com o mesmo número.', 'sefaz'],
        109 => ['Serviço Paralisado sem Previsão', 'A SEFAZ está fora do ar sem previsão de retorno.', 'Tente mais tarde. Se for urgente, fale com o contador sobre a emissão em contingência (SVC).', 'sefaz'],
        110 => ['Uso Denegado', 'A SEFAZ negou o uso da nota por irregularidade cadastral.', 'O número fica registrado como denegado e não pode ser reutilizado. Regularize o cadastro e emita uma nova nota.', null],
        204 => ['Duplicidade de NF-e', 'Esta nota já foi autorizada antes (a resposta anterior se perdeu).', 'Use "Consultar na SEFAZ" para recuperar o protocolo de autorização.', 'sefaz'],
        206 => ['NF-e já está inutilizada na Base de dados da SEFAZ', 'Este número foi inutilizado e não pode mais ser usado.', 'Ajuste o próximo número da série nas configurações fiscais e emita de novo.', 'numeracao'],
        207 => ['CNPJ do emitente inválido', 'O CNPJ da empresa está incorreto.', 'Corrija o CNPJ do emitente em Fiscal › Configurações.', 'emitente'],
        208 => ['CNPJ do destinatário inválido', 'O CNPJ do cliente está incorreto.', 'Corrija o CNPJ no cadastro do cliente e reemita.', 'destinatario'],
        209 => ['IE do emitente inválida', 'A inscrição estadual da empresa não confere.', 'Confira a IE do emitente em Fiscal › Configurações.', 'emitente'],
        210 => ['IE do destinatário inválida', 'A inscrição estadual do cliente não confere com a UF.', 'Confira a IE no cadastro do cliente (ou marque como não contribuinte) e reemita.', 'destinatario'],
        213 => ['CNPJ-Base do Emitente difere do CNPJ-Base do Certificado Digital', 'O certificado digital é de outra empresa.', 'Instale o certificado A1 da própria empresa em Fiscal › Configurações.', 'certificado'],
        215 => ['Falha no schema XML', 'O arquivo da nota está fora do leiaute.', 'Confira os dados indicados e reemita.', null],
        217 => ['NF-e não consta na base de dados da SEFAZ', 'A SEFAZ não recebeu esta nota.', 'Clique em "Transmitir novamente".', 'sefaz'],
        225 => ['Falha no Schema XML da NFe', 'Algum campo está fora do formato exigido.', 'Corrija o campo indicado e reemita.', null],
        228 => ['Data de Emissão muito atrasada', 'A data de emissão passou do prazo aceito.', 'Reemita: a nota é gerada com a data e hora de agora.', null],
        232 => ['IE do destinatário não informada', 'Cliente contribuinte do ICMS sem inscrição estadual.', 'Informe a IE no cadastro do cliente ou altere a situação no ICMS para não contribuinte.', 'destinatario'],
        233 => ['IE do destinatário não cadastrada', 'A IE do cliente não existe no cadastro da SEFAZ.', 'Confirme a IE com o cliente (consulta do SINTEGRA) e corrija o cadastro.', 'destinatario'],
        236 => ['Chave de Acesso com dígito verificador inválido', 'A chave de acesso foi montada com erro.', 'Reemita a nota; se persistir, acione o suporte.', null],
        252 => ['Ambiente informado diverge do Ambiente de recebimento', 'A nota foi gerada para um ambiente e enviada para outro.', 'Confira o ambiente (homologação/produção) em Fiscal › Configurações e reemita.', 'configuracao'],
        280 => ['Certificado Transmissor inválido', 'O certificado digital não foi aceito pela SEFAZ.', 'Instale um certificado A1 ICP-Brasil válido em Fiscal › Configurações.', 'certificado'],
        281 => ['Certificado Transmissor Data Validade', 'O certificado digital está vencido.', 'Renove o certificado A1 e instale o novo arquivo.', 'certificado'],
        290 => ['Certificado Assinatura inválido', 'O certificado usado na assinatura não foi aceito.', 'Instale um certificado A1 ICP-Brasil válido.', 'certificado'],
        291 => ['Certificado Assinatura Data Validade', 'O certificado usado na assinatura está vencido.', 'Renove o certificado A1 e instale o novo arquivo.', 'certificado'],
        297 => ['Assinatura difere do calculado', 'O conteúdo da nota foi alterado depois de assinado.', 'Reemita a nota (ela é assinada de novo).', null],
        298 => ['Assinatura difere do padrão do Sistema', 'A assinatura digital está fora do padrão.', 'Reemita a nota; se persistir, reinstale o certificado.', 'certificado'],
        301 => ['Uso Denegado: Irregularidade fiscal do emitente', 'A SEFAZ bloqueou a empresa por irregularidade fiscal.', 'Procure o contador para regularizar a inscrição estadual. O número fica denegado e não pode ser reutilizado.', null],
        302 => ['Uso Denegado: Irregularidade fiscal do destinatário', 'O cliente está com a inscrição estadual irregular.', 'Consulte a situação cadastral do cliente. O número fica denegado e não pode ser reutilizado.', null],
        303 => ['Uso Denegado: Destinatário não habilitado a operar na UF', 'O cliente não está habilitado a operar.', 'Consulte a situação cadastral do cliente. O número fica denegado e não pode ser reutilizado.', null],
        502 => ['Erro na Chave de Acesso - Campo Id não corresponde à concatenação dos campos correspondentes', 'A chave de acesso não confere com os dados da nota.', 'Reemita a nota.', null],
        518 => ['CFOP de entrada para NF-e de saída', 'A nota é de saída (tpNF 1) mas o item tem CFOP de entrada (1xxx/2xxx).', 'Confira o tipo da nota e o CFOP do item e reemita.', 'itens'],
        519 => ['CFOP de saída para NF-e de entrada', 'A nota é de entrada (tpNF 0) mas o item tem CFOP de saída (5xxx/6xxx).', 'Confira o tipo da nota e o CFOP do item e reemita.', 'itens'],
        523 => ['CFOP não é de Operação Estadual e UF emitente igual à UF destinatário', 'Venda dentro do estado com CFOP interestadual (6xxx).', 'Confira a UF do cliente e o grupo tributário do produto e reemita.', 'destinatario'],
        524 => ['CFOP de Operação Estadual e UF emitente difere da UF destinatário', 'Venda para outro estado com CFOP estadual (5xxx).', 'Confira a UF do cliente e o grupo tributário do produto e reemita.', 'destinatario'],
        531 => ['Total da BC ICMS difere do somatório dos itens', 'Os totais da nota não batem com os itens.', 'Reemita; se persistir, acione o suporte.', null],
        532 => ['Total do ICMS difere do somatório dos itens', 'Os totais da nota não batem com os itens.', 'Reemita; se persistir, acione o suporte.', null],
        535 => ['Total do Frete difere do somatório dos itens', 'O frete total não bate com o rateio nos itens.', 'Reemita; se persistir, acione o suporte.', null],
        537 => ['Total do Desconto difere do somatório dos itens', 'O desconto total não bate com o rateio nos itens.', 'Reemita; se persistir, acione o suporte.', null],
        538 => ['Total do IPI difere do somatório dos itens', 'O IPI total não bate com os itens.', 'Reemita; se persistir, acione o suporte.', null],
        539 => ['Duplicidade de NF-e com diferença na Chave de Acesso', 'Já existe na SEFAZ outra nota com este número e série.', 'Consulte as notas desta série; ajuste o próximo número em Fiscal › Configurações e reemita.', 'numeracao'],
        564 => ['Total do Produto / Serviço difere do somatório dos itens', 'O total dos produtos não bate com os itens.', 'Reemita; se persistir, acione o suporte.', null],
        590 => ['Informado CSOSN para emissor que não é do Simples Nacional (CRT diferente de 1)', 'O grupo tributário usa CSOSN, mas a empresa não é do Simples.', 'Ajuste o regime (CRT) do emitente ou o grupo tributário do produto.', 'produto'],
        591 => ['Informado CST para emissor do Simples Nacional (CRT=1)', 'O grupo tributário usa CST, mas a empresa é do Simples Nacional.', 'Use um grupo tributário com CSOSN (ex.: 102) no produto.', 'produto'],
        598 => ['NF-e emitida em ambiente de homologação com Razão Social do destinatário diferente de NF-E EMITIDA EM AMBIENTE DE HOMOLOGACAO - SEM VALOR FISCAL', 'Em homologação o destinatário precisa sair com o texto padrão.', 'Reemita a nota.', null],
        602 => ['Total do PIS difere do somatório dos itens sujeitos ao ICMS', 'O PIS total não bate com os itens.', 'Reemita; se persistir, acione o suporte.', null],
        603 => ['Total do COFINS difere do somatório dos itens sujeitos ao ICMS', 'A COFINS total não bate com os itens.', 'Reemita; se persistir, acione o suporte.', null],
        610 => ['Total da NF difere do somatório dos Valores compõe o valor Total da NF.', 'O valor total da nota não fecha com produtos, descontos e acréscimos.', 'Reemita; se persistir, acione o suporte.', null],
        611 => ['cEAN inválido', 'O código de barras (GTIN) de um produto é inválido.', 'Corrija o código de barras do produto (ou deixe em branco) e reemita.', 'produto'],
        629 => ['Valor do Produto difere do produto Valor Unitário de Comercialização e Quantidade Comercial', 'Quantidade × preço não bate com o total do item.', 'Reemita; se persistir, acione o suporte.', null],
        696 => ['Operação com não contribuinte deve indicar operação com consumidor final', 'Venda para não contribuinte do ICMS precisa ser marcada como consumidor final.', 'Na emissão, marque "Consumidor final" ou corrija a situação no ICMS do cliente.', 'destinatario'],
        703 => ['Data-Hora de Emissão posterior ao horário de recebimento', 'O relógio do servidor está adiantado.', 'Acerte a data/hora do servidor e reemita.', null],
        778 => ['Informado NCM inexistente', 'O NCM de um produto não existe na tabela oficial (TIPI).', 'Corrija o NCM do produto (8 dígitos) e clique em "Reemitir" — o número da nota continua o mesmo.', 'produto'],
        806 => ['Operação com ICMS-ST sem informação do CEST', 'Produto com substituição tributária sem o código CEST.', 'Informe o CEST no cadastro do produto e reemita.', 'produto'],
        865 => ['Total dos pagamentos menor que o total da nota', 'As formas de pagamento não cobrem o valor da nota.', 'Confira os pagamentos da venda e reemita.', 'venda'],
        972 => ['Obrigatória as informações do responsável técnico', 'A UF exige os dados do responsável técnico pelo sistema.', 'Preencha "Responsável técnico" em Fiscal › Configurações e reemita.', 'configuracao'],
        999 => ['Erro não catalogado', 'A SEFAZ recusou a nota por um motivo não previsto.', 'Tente reemitir em alguns minutos; se persistir, acione o suporte com a chave da nota.', null],
    ];

    /** Texto oficial da SEFAZ para o código (o simulador usa o mesmo texto). */
    public static function textoOficial(int $cstat): string
    {
        $t = self::MAPA[$cstat][0] ?? 'Rejeição não catalogada';
        return $cstat >= 200 && !in_array($cstat, [301, 302, 303], true) ? 'Rejeição: ' . $t : $t;
    }

    /**
     * Explicação para a tela.
     * @return array{codigo:int,oficial:string,explicacao:string,acao:string,onde:?string,item:?int}
     */
    public static function explicar(int $cstat, ?string $xMotivo = null): array
    {
        $m = self::MAPA[$cstat] ?? null;
        $item = $xMotivo !== null && preg_match('/nItem\s*:?\s*(\d+)/i', $xMotivo, $x) ? (int) $x[1] : null;
        return [
            'codigo' => $cstat,
            'oficial' => $xMotivo ?: self::textoOficial($cstat),
            'explicacao' => $m[1] ?? 'A SEFAZ recusou a nota.',
            'acao' => $m[2] ?? 'Corrija o que a mensagem da SEFAZ indica e clique em "Reemitir" — o número da nota continua o mesmo.',
            'onde' => $m[3] ?? null,
            'item' => $item,
        ];
    }

    /** Códigos que o simulador pode forçar na próxima transmissão (para treinar o fluxo de rejeição). */
    public static function simulaveis(): array
    {
        $out = [];
        foreach ([778, 233, 539, 806, 972, 108, 301] as $c) {
            $out[$c] = $c . ' — ' . self::MAPA[$c][1];
        }
        return $out;
    }
}
