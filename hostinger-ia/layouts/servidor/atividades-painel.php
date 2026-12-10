<?php if (!defined('VERSAO')) { http_response_code(404); exit; } ?>
<?php /* Layouts ilustrados da folha impressa. Só com o nonce da página
         (index.php): fora dela o seletor fica escondido e a impressão
         segue no formato simples. */ ?>
<?php if (isset($nonce)): ?>
<link rel="stylesheet" href="assets/css/atividades-layouts.css?v=<?= VERSAO ?>">
<script nonce="<?= h($nonce) ?>" src="assets/js/atividades-layouts.js?v=<?= VERSAO ?>"></script>
<script nonce="<?= h($nonce) ?>" src="assets/js/atividades-impressao.js?v=<?= VERSAO ?>"></script>
<?php endif; ?>
<main class="tela" id="t-atv" hidden>
<header class="cabecalho-mod"><div class="txt"><h1>Atividades e provas</h1><p class="sub">Parta da biblioteca, desenvolva o planejamento e revise as questões antes de entregar à turma.</p></div></header>
<div class="atv-layout">
<section class="painel">
<h2>Montar material</h2>
<label class="campo">Tipo<select id="atv-tipo"><option value="atividade">Atividade estruturada</option><option value="prova">Prova</option></select></label>
<label class="campo">Buscar conteúdo<input id="atv-busca" type="search" placeholder="Assunto, série ou disciplina"></label>
<label class="campo">Conteúdo da biblioteca<select id="atv-tema"></select></label>
<label class="campo">Modelo de atividade<select id="atv-modelo"></select></label>
<div id="atv-layout-campo" hidden><label class="campo">Layout da folha impressa<select id="atv-layout"></select></label>
<p id="atv-layout-desc" class="sub"></p></div>
<label class="campo">Quantidade de questões<input id="atv-quantidade" type="number" min="1" max="20" value="6"></label>
<button class="botao forte" id="atv-montar">Montar com a biblioteca</button>
<button class="botao" id="atv-acrescentar">Acrescentar questões deste conteúdo</button>
<hr><h2>Meus materiais</h2><button class="botao mini" id="atv-listar">Atualizar lista</button><div id="atv-salvos"></div>
</section>
<section class="painel">
<p id="atv-aviso" role="status" aria-live="polite">Escolha um conteúdo para começar.</p>
<form id="atv-editor" hidden>
<fieldset id="atv-campos" class="atv-campos">
<label class="campo">Título<input id="atv-titulo" required maxlength="160"></label>
<label class="campo">Turma<input id="atv-turma" maxlength="60"></label>
<label class="campo">Objetivos de aprendizagem<textarea id="atv-objetivos" rows="3" maxlength="3000"></textarea></label>
<label class="campo">Orientações ao aluno<textarea id="atv-instrucoes" rows="3" maxlength="3000"></textarea></label>
<details><summary>Planejamento do professor e adaptações</summary>
<label class="campo">Etapas, tempo e recursos<textarea id="atv-etapas" rows="10" maxlength="8000"></textarea></label>
<label class="campo">Rubrica e critérios de correção<textarea id="atv-criterios" rows="6" maxlength="3000"></textarea></label>
<label class="campo">Adaptações e aprofundamento<textarea id="atv-adaptacoes" rows="4" maxlength="3000"></textarea></label>
<button class="botao" type="button" id="atv-ia" disabled hidden>Desenvolver planejamento com IA</button>
<p id="atv-ia-estado" class="sub" hidden></p>
</details>
<h2>Questões <span id="atv-total"></span></h2><p class="sub">Gabaritos ficam somente na versão do professor. Questões abertas incluem critérios, que você deve revisar.</p>
<div id="atv-questoes"></div>
<button class="botao" type="button" id="atv-adicionar">Adicionar questão autoral</button>
<div class="linha atv-acoes">
<button class="botao forte" type="submit">Salvar na minha conta</button>
<button class="botao" type="button" id="atv-aluno">Imprimir aluno / PDF</button>
<button class="botao" type="button" id="atv-professor">Imprimir gabarito</button>
</div></fieldset></form>
</section></div></main>
