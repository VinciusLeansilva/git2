<?php
/* =====================================================================
   inicio.php — página de apresentação (landing)
   ---------------------------------------------------------------------
   É a porta de entrada pública. Quem já está logado é mandado direto
   para o sistema; quem não está vê a apresentação e o botão de entrar.
   ===================================================================== */
declare(strict_types=1);
require __DIR__ . '/config.php';
iniciarSessao();
cabecalhosSeguranca();

if (professorLogado()) { header('Location: index.php'); exit; }
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>Aula Viva · Aulas prontas em 9 disciplinas da BNCC</title>
<meta name="description" content="Aulas prontas de Matemática, Física, Química, Português, Ciências, Biologia, História, Filosofia e Sociologia: 833 assuntos da BNCC, do 1º ano do Fundamental à 3ª série do Médio, com modo projetor, sistematização e atividades.">
<!-- ---------------------------------------------------------------------
     Visibilidade para buscadores e ferramentas de IA (ChatGPT, Claude,
     Perplexity, Gemini...). Endereço canônico, prévia ao compartilhar
     (Open Graph) e dados estruturados (JSON-LD) dizendo O QUE é o Aula
     Viva. O JSON-LD é dado, não código: a CSP não o bloqueia porque o
     navegador nunca o executa. Resumo em texto: /llms.txt
     --------------------------------------------------------------------- -->
<link rel="canonical" href="https://aulaviva.net.br/inicio.php">
<meta name="robots" content="index, follow, max-snippet:-1, max-image-preview:large">
<link rel="alternate" type="text/plain" href="https://aulaviva.net.br/llms.txt" title="Resumo do Aula Viva para ferramentas de IA">
<meta property="og:type" content="website">
<meta property="og:locale" content="pt_BR">
<meta property="og:site_name" content="Aula Viva">
<meta property="og:url" content="https://aulaviva.net.br/inicio.php">
<meta property="og:title" content="Aula Viva · Aulas prontas em 9 disciplinas da BNCC">
<meta property="og:description" content="833 assuntos da BNCC em Matemática, Física, Química, Português, Ciências, Biologia, História, Filosofia e Sociologia, do 1º ano do Fundamental à 3ª série do Médio, com exemplo resolvido passo a passo, modo projetor e sistematização.">
<meta property="og:image" content="https://aulaviva.net.br/assets/icones/icone-512.png">
<meta property="og:image:width" content="512">
<meta property="og:image:height" content="512">
<meta property="og:image:alt" content="Logotipo do Aula Viva">
<meta name="twitter:card" content="summary">
<script type="application/ld+json">
{
  "@context": "https://schema.org",
  "@graph": [
    {
      "@type": "Organization",
      "@id": "https://aulaviva.net.br/#organizacao",
      "name": "Aula Viva",
      "url": "https://aulaviva.net.br/",
      "logo": "https://aulaviva.net.br/assets/icones/icone-512.png"
    },
    {
      "@type": "WebSite",
      "@id": "https://aulaviva.net.br/#site",
      "name": "Aula Viva",
      "url": "https://aulaviva.net.br/",
      "inLanguage": "pt-BR",
      "publisher": {"@id": "https://aulaviva.net.br/#organizacao"}
    },
    {
      "@type": "WebApplication",
      "@id": "https://aulaviva.net.br/#aplicativo",
      "name": "Aula Viva",
      "url": "https://aulaviva.net.br/inicio.php",
      "description": "Sistema web para professores da Educação Básica no Brasil: aulas prontas para projetar em sala, com 833 assuntos alinhados à BNCC em nove disciplinas (Matemática, Física, Química, Português, Ciências, Biologia, História, Filosofia e Sociologia), do 1º ano do Ensino Fundamental à 3ª série do Ensino Médio. Cada assunto tem exemplo resolvido passo a passo, prática e sistematização.",
      "applicationCategory": "EducationalApplication",
      "operatingSystem": "Navegador web (Windows, macOS, Linux, Android, iOS); instalável como aplicativo (PWA)",
      "inLanguage": "pt-BR",
      "image": "https://aulaviva.net.br/assets/icones/icone-512.png",
      "publisher": {"@id": "https://aulaviva.net.br/#organizacao"},
      "audience": {"@type": "EducationalAudience", "educationalRole": "teacher", "audienceType": "Professores do Ensino Fundamental e do Ensino Médio"},
      "educationalAlignment": {"@type": "AlignmentObject", "alignmentType": "educationalFramework", "educationalFramework": "BNCC (Base Nacional Comum Curricular)"},
      "about": ["Matemática", "Física", "Química", "Língua Portuguesa", "Ciências", "Biologia", "História", "Filosofia", "Sociologia"],
      "featureList": [
        "833 assuntos alinhados à BNCC em 44 eixos, com 3.810 passos de resolução",
        "Modo projetor em tela cheia com letra ajustável e alto contraste",
        "Celular como controle remoto pelo QR code",
        "Sistematização em quatro etapas ao fim de cada aula",
        "Roteiro de aula e folha do aluno com gabarito passo a passo",
        "Atividades e provas a partir de modelos",
        "Turma, chamada, notas, registro de aulas e horários",
        "Calculadora com passo a passo para Matemática",
        "Funciona como aplicativo instalável, inclusive sem internet para o que já foi aberto"
      ]
    },
    {
      "@type": "WebPage",
      "@id": "https://aulaviva.net.br/inicio.php#pagina",
      "url": "https://aulaviva.net.br/inicio.php",
      "name": "Aula Viva · Aulas prontas em 9 disciplinas da BNCC",
      "inLanguage": "pt-BR",
      "isPartOf": {"@id": "https://aulaviva.net.br/#site"},
      "about": {"@id": "https://aulaviva.net.br/#aplicativo"}
    }
  ]
}
</script>
<link rel="stylesheet" href="assets/css/estilo.css?v=<?= VERSAO ?>">
<link rel="stylesheet" href="assets/css/inicio.css?v=<?= VERSAO ?>">
<link rel="manifest" href="manifest.json">
<meta name="theme-color" content="#ffffff">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="default">
<meta name="apple-mobile-web-app-title" content="Aula Viva">
<link rel="apple-touch-icon" href="assets/icones/apple-touch-icon.png">
<link rel="icon" type="image/png" sizes="192x192" href="assets/icones/icone-192.png">
<!-- a vitrine segue o tema escolhido no sistema (ou o do aparelho) -->
<script src="assets/js/tema.js?v=<?= VERSAO ?>"></script>
</head>
<body class="ini">
<?php
/* As duas portas extras só aparecem quando existem de verdade: a conta de
   demonstração no ar (a mesma pergunta do login.php) e o pedido de conta
   aberto pelo administrador. Perguntadas uma vez só, valem para a página. */
$temDemo   = contaDemoDisponivel();
$pedeConta = cadastroAberto();
?>
<a class="ini-pular" href="#conteudo">Pular para o conteúdo</a>

<header class="ini-topo">
  <div class="ini-larg">
    <a class="ini-marca" href="inicio.php"><span class="ini-sinal" aria-hidden="true">∑</span>Aula Viva</a>
    <nav class="ini-nav" aria-label="Seções da página">
      <ul>
        <li><a href="#disciplinas">Disciplinas</a></li>
        <li><a href="#sistematizacao">Sistematização</a></li>
        <li><a href="#como">Como funciona</a></li>
      </ul>
    </nav>
    <a class="ini-botao ini-botao-topo" href="login.php">Entrar</a>
  </div>
</header>

<main id="conteudo" tabindex="-1">

<!-- ---------------- abertura: o produto, não números soltos ---------------- -->
<section class="ini-hero" aria-labelledby="ini-titulo">
  <div class="ini-larg">
    <div class="ini-hero-texto">
      <p class="ini-sobre">Do 1º ano do Fundamental à 3ª série do Ensino Médio</p>
      <h1 class="ini-h1" id="ini-titulo">Aula pronta para projetar, em nove disciplinas.</h1>
      <p class="ini-lead">
        <strong>Matemática, Física, Química, Português, Ciências, Biologia,
        História, Filosofia e Sociologia.</strong> São 833 assuntos alinhados à BNCC, cada
        um com exemplo resolvido passo a passo, prática e uma sistematização para
        fechar a aula.
      </p>
      <div class="ini-acoes">
        <a class="ini-botao ini-botao-principal" href="login.php">Entrar na sua conta</a>
        <?php if ($temDemo): ?>
        <?php /* O MESMO formulário do botão "Entrar na demonstração" do
                 login.php: mesmos campos e o token CSRF desta sessão. */ ?>
        <form method="post" action="login.php" class="ini-demo">
          <input type="hidden" name="csrf" value="<?= h(tokenCsrf()) ?>">
          <input type="hidden" name="email" value="<?= h(DEMO_EMAIL) ?>">
          <input type="hidden" name="senha" value="<?= h(DEMO_SENHA) ?>">
          <button class="ini-botao ini-botao-sec" type="submit">Experimentar a demonstração</button>
        </form>
        <?php endif; ?>
      </div>
      <?php if ($temDemo || $pedeConta): ?>
      <p class="ini-nota">
        <?php if ($temDemo): ?>A demonstração mostra assuntos das nove disciplinas, só para leitura: nada é salvo.<?php endif; ?>
        <?php if ($pedeConta): ?>Ainda não tem conta? <a href="cadastro.php">Peça a sua</a>.<?php endif; ?>
      </p>
      <?php endif; ?>
    </div>

    <div class="ini-vitrine">
      <!-- Sem JavaScript: aparece só o primeiro slide, sem as abas. -->
      <div class="ini-abas-linha" hidden>
        <p class="ini-abas-rot" id="ini-abas-rot">Veja um slide de</p>
        <div class="ini-abas" role="tablist" aria-labelledby="ini-abas-rot">
          <button class="ini-aba" type="button" role="tab" id="ini-aba-his" aria-controls="ini-ex-his" aria-selected="true">História</button>
          <button class="ini-aba" type="button" role="tab" id="ini-aba-bio" aria-controls="ini-ex-bio" aria-selected="false" tabindex="-1">Biologia</button>
          <button class="ini-aba" type="button" role="tab" id="ini-aba-mat" aria-controls="ini-ex-mat" aria-selected="false" tabindex="-1">Matemática</button>
        </div>
      </div>

      <div class="ini-paineis">
        <figure class="ini-painel" id="ini-ex-his">
          <div class="ini-quadro">
            <p class="ini-q-topo"><span>História · 1ª série · Processos históricos e fontes</span><span>Exemplo resolvido</span></p>
            <p class="ini-q-titulo">Tempo histórico, sincronia, diacronia e crítica documental</p>
            <p class="ini-q-enun">Um município encontra, no mesmo quarteirão, cacos de cerâmica tupi-guarani datados de 1450, uma ata da Câmara de 1560 descrevendo a terra como vazia antes dos colonos e relatos orais guarani atuais sobre antigas aldeias no local. Como o historiador articula essas fontes e temporalidades?</p>
            <ol class="ini-q-passos">
              <li>
                <p class="ini-q-expr">Fontes: <span class="ini-alvo">material</span> (cerâmica, 1450)<br><span class="ini-alvo">escrita oficial</span> (ata, 1560) e <span class="ini-alvo">oral</span> (memória guarani)</p>
                <p class="ini-q-pq">A Escola dos Annales ampliou a noção de documento: vestígios arqueológicos e tradição oral têm estatuto de fonte tanto quanto textos oficiais.</p>
              </li>
              <li>
                <p class="ini-q-expr">Crítica documental: ata da Câmara (1560)<br>Intencionalidade: <span class="ini-alvo">justificar a posse colonial</span></p>
                <p class="ini-q-pq">Nenhuma fonte é espelho neutro: a ata expressa o interesse jurídico dos colonizadores em apagar a ocupação indígena anterior.</p>
              </li>
            </ol>
            <div class="ini-q-trilha" aria-hidden="true"><i class="feito"></i><i class="feito"></i><i class="agora"></i><i></i><i></i><i></i></div>
          </div>
          <figcaption>Trecho do acervo: assunto HIS101, os dois primeiros dos quatro passos do exemplo.</figcaption>
        </figure>

        <figure class="ini-painel" id="ini-ex-bio" hidden>
          <div class="ini-quadro">
            <p class="ini-q-topo"><span>Biologia · 1ª série · Citologia</span><span>Exemplo resolvido</span></p>
            <p class="ini-q-titulo">Membrana plasmática, osmose e transporte celular</p>
            <p class="ini-q-enun">O plasma sanguíneo humano é isotônico a uma solução aquosa de cloreto de sódio (NaCl) a 0,9% m/V, equivalente a 9 g de sal por litro de solução. […] O que ocorreria com as hemácias de um paciente se ele recebesse água destilada pura na veia em vez de soro fisiológico?</p>
            <ol class="ini-q-passos">
              <li>
                <p class="ini-q-expr">concentração isotônica = 0,9% m/V = <span class="ini-alvo">9 g/L</span></p>
                <p class="ini-q-pq">Em cada 100 mL há 0,9 g de NaCl; multiplicando por 10, em 1.000 mL (1 L) há 9 g.</p>
              </li>
              <li>
                <p class="ini-q-expr">água destilada (meio hipotônico) → entrada de água por <span class="ini-alvo">osmose</span> → hemólise</p>
                <p class="ini-q-pq">O solvente atravessa a membrana do meio menos concentrado para o interior hipertônico da hemácia.</p>
              </li>
            </ol>
            <div class="ini-q-trilha" aria-hidden="true"><i class="feito"></i><i class="feito"></i><i class="agora"></i><i></i><i></i><i></i><i></i></div>
          </div>
          <figcaption>Trecho do acervo: assunto BIO102, passos 1 e 4 dos cinco do exemplo.</figcaption>
        </figure>

        <figure class="ini-painel" id="ini-ex-mat" hidden>
          <div class="ini-quadro">
            <p class="ini-q-topo"><span>Matemática · 7º ano · Álgebra</span><span>Exemplo resolvido</span></p>
            <p class="ini-q-titulo">Equações polinomiais do 1º grau</p>
            <p class="ini-q-enun">A turma foi ao museu. O ônibus custou R$ 120,00 no total e cada aluno pagou um ingresso de R$ 15,00. Ao todo, o passeio saiu por R$ 570,00. Quantos alunos foram?</p>
            <ol class="ini-q-passos">
              <li>
                <p class="ini-q-expr"><span class="ini-alvo">15x</span> + 120 = 570</p>
                <p class="ini-q-pq">Chamamos de x o número de alunos. Cada um custa 15 reais, e o ônibus entra uma vez só.</p>
              </li>
              <li>
                <p class="ini-q-expr">15x + 120 <span class="ini-alvo">− 120</span> = 570 <span class="ini-alvo">− 120</span><br>15x = 450</p>
                <p class="ini-q-pq">A equação é uma balança: tirando 120 dos dois lados, ela continua equilibrada. Tirar de um lado só é o engano comum.</p>
              </li>
              <li>
                <p class="ini-q-expr">15x ÷ <span class="ini-alvo">15</span> = 450 ÷ <span class="ini-alvo">15</span><br>x = 30</p>
                <p class="ini-q-pq">O 15 multiplica o x. Dividimos os dois lados por 15 para deixar o x sozinho.</p>
              </li>
            </ol>
            <div class="ini-q-trilha" aria-hidden="true"><i class="feito"></i><i class="feito"></i><i class="agora"></i><i></i><i></i><i></i><i></i></div>
          </div>
          <figcaption>Trecho do acervo: assunto EF07MA18, os três primeiros dos quatro passos do exemplo.</figcaption>
        </figure>
      </div>
    </div>
  </div>
</section>

<!-- ---------------- as nove disciplinas ---------------- -->
<section class="ini-secao ini-disc" id="disciplinas" aria-labelledby="ini-disc-t">
  <div class="ini-larg">
    <div class="ini-cabeca">
      <h2 class="ini-h2" id="ini-disc-t">As nove disciplinas</h2>
      <p class="ini-intro">833 assuntos em 44 eixos, com 3.810 passos de resolução
        escritos um a um. Matemática, Português e História vão do 1º ano do
        Fundamental à 3ª série do Médio; Ciências cobre do 1º ao 9º ano; Física,
        Química, Biologia, Filosofia e Sociologia, as três séries do Ensino Médio.</p>
      <p class="ini-intro ini-intro-fraca">As cores são as mesmas dos eixos dentro do sistema.</p>
    </div>

    <ul class="ini-disc-lista">
      <li class="ini-disc-item ini-disc-mat">
        <h3>Matemática</h3>
        <p class="ini-disc-alc">1º ano do Fundamental à 3ª série do Médio · 12 séries</p>
        <p class="ini-disc-qtd"><b>389</b> assuntos</p>
        <ul class="ini-eixos" aria-label="Eixos de Matemática">
          <li class="x-num">Números</li><li class="x-alg">Álgebra</li><li class="x-geo">Geometria</li><li class="x-gra">Grandezas e medidas</li><li class="x-pro">Probabilidade e estatística</li>
        </ul>
      </li>
      <li class="ini-disc-item">
        <h3>Física</h3>
        <p class="ini-disc-alc">1ª a 3ª série do Médio</p>
        <p class="ini-disc-qtd"><b>54</b> assuntos</p>
        <ul class="ini-eixos" aria-label="Eixos de Física">
          <li class="x-num">Mecânica</li><li class="x-geo">Termologia</li><li class="x-alg">Ondulatória e Óptica</li><li class="x-gra">Eletromagnetismo</li><li class="x-pro">Física Moderna</li>
        </ul>
      </li>
      <li class="ini-disc-item">
        <h3>Química</h3>
        <p class="ini-disc-alc">1ª a 3ª série do Médio</p>
        <p class="ini-disc-qtd"><b>54</b> assuntos</p>
        <ul class="ini-eixos" aria-label="Eixos de Química">
          <li class="x-num">Química Geral</li><li class="x-gra">Físico-Química</li><li class="x-pro">Química Orgânica</li><li class="x-geo">Química Ambiental</li>
        </ul>
      </li>
      <li class="ini-disc-item">
        <h3>Português</h3>
        <p class="ini-disc-alc">1º ano do Fundamental à 3ª série do Médio · 12 séries</p>
        <p class="ini-disc-qtd"><b>96</b> assuntos</p>
        <ul class="ini-eixos" aria-label="Eixos de Português">
          <li class="x-num">Interpretação textual</li><li class="x-alg">Gêneros textuais</li><li class="x-geo">Gramática aplicada</li><li class="x-gra">Literatura brasileira</li><li class="x-pro">Estrutura de redação</li><li class="x-geo">Alfabetização e ortografia</li>
        </ul>
      </li>
      <li class="ini-disc-item">
        <h3>Ciências</h3>
        <p class="ini-disc-alc">1º ao 9º ano do Fundamental</p>
        <p class="ini-disc-qtd"><b>72</b> assuntos</p>
        <ul class="ini-eixos" aria-label="Eixos de Ciências">
          <li class="x-num">Matéria e energia</li><li class="x-pro">Vida e evolução</li><li class="x-alg">Terra e Universo</li>
        </ul>
      </li>
      <li class="ini-disc-item">
        <h3>Biologia</h3>
        <p class="ini-disc-alc">1ª a 3ª série do Médio</p>
        <p class="ini-disc-qtd"><b>24</b> assuntos</p>
        <ul class="ini-eixos" aria-label="Eixos de Biologia">
          <li class="x-num">Citologia</li><li class="x-alg">Genética</li><li class="x-pro">Ecologia</li><li class="x-geo">Fisiologia humana</li><li class="x-gra">Evolução</li>
        </ul>
      </li>
      <li class="ini-disc-item">
        <h3>História</h3>
        <p class="ini-disc-alc">1º ano do Fundamental à 3ª série do Médio · 12 séries</p>
        <p class="ini-disc-qtd"><b>96</b> assuntos</p>
        <ul class="ini-eixos" aria-label="Eixos de História">
          <li class="x-num">Antiguidade e Idade Média</li><li class="x-alg">Idade Moderna e Brasil Colonial</li><li class="x-geo">Revoluções e Brasil Império</li><li class="x-gra">Idade Contemporânea e República</li><li class="x-pro">Processos históricos e fontes</li><li class="x-pro">Identidade, comunidade e lugar</li>
        </ul>
      </li>
      <li class="ini-disc-item">
        <h3>Filosofia</h3>
        <p class="ini-disc-alc">1ª a 3ª série do Médio</p>
        <p class="ini-disc-qtd"><b>24</b> assuntos</p>
        <ul class="ini-eixos" aria-label="Eixos de Filosofia">
          <li class="x-num">Filosofia Antiga e Medieval</li><li class="x-alg">Filosofia Moderna e Contemporânea</li><li class="x-geo">Teoria do conhecimento e Lógica</li><li class="x-gra">Ética</li><li class="x-pro">Filosofia Política</li>
        </ul>
      </li>
      <li class="ini-disc-item">
        <h3>Sociologia</h3>
        <p class="ini-disc-alc">1ª a 3ª série do Médio</p>
        <p class="ini-disc-qtd"><b>24</b> assuntos</p>
        <ul class="ini-eixos" aria-label="Eixos de Sociologia">
          <li class="x-num">Pensadores clássicos</li><li class="x-alg">Cultura e indústria cultural</li><li class="x-geo">Estratificação social</li><li class="x-gra">Trabalho e produção</li><li class="x-pro">Cidadania e movimentos sociais</li>
        </ul>
      </li>
    </ul>
  </div>
</section>

<!-- ---------------- sistematização: as quatro etapas, abertas ---------------- -->
<section class="ini-secao ini-sis" id="sistematizacao" aria-labelledby="ini-sis-t">
  <div class="ini-larg">
    <div class="ini-cabeca ini-cabeca-larga">
      <h2 class="ini-h2" id="ini-sis-t">Toda aula fecha com uma sistematização</h2>
      <p class="ini-intro">Cada assunto vira uma aula nesta ordem. Antes do fechamento,
        o quadro organiza o que a turma viu em quatro etapas.</p>
      <ol class="ini-trilha" aria-label="As partes de cada aula">
        <li>Abertura</li>
        <li>Conceito</li>
        <li>Exemplo resolvido</li>
        <li>Experimente <span class="ini-trilha-obs">(quando houver)</span></li>
        <li>Prática <span class="ini-trilha-obs">(respostas escondidas)</span></li>
        <li aria-current="step">Sistematização</li>
        <li>Fechamento</li>
      </ol>
    </div>

    <figure class="ini-sis-fig">
      <div class="ini-quadro ini-sis-quadro">
        <p class="ini-q-topo"><span>História · 1ª série · HIS101</span><span>Sistematizando o que aprendemos</span></p>
        <p class="ini-q-titulo">Tempo histórico, sincronia, diacronia e crítica documental</p>
        <div class="ini-sis-grade">
          <div class="ini-sis-etapa">
            <h3>1. Síntese e mapa</h3>
            <p class="ini-sis-sintese">O conhecimento histórico nasce do diálogo crítico entre perguntas do presente e vestígios diversos do passado, articulando múltiplas durações temporais sem anacronismo.</p>
            <ol class="ini-sis-mapa" aria-label="Mapa de conceitos">
              <li><strong>Vestígios do passado</strong><span>Textos, objetos, imagens e relatos orais preservados</span></li>
              <li><strong>Crítica documental</strong><span>Análise de autoria, contexto, silêncios e interesses</span></li>
              <li><strong>Escalas temporais</strong><span>Sincronia, diacronia, rupturas e permanências</span></li>
              <li><strong>Narrativa histórica</strong><span>Interpretação fundamentada em evidências verificáveis</span></li>
            </ol>
          </div>

          <div class="ini-sis-etapa">
            <h3>2. Conexões e quadro</h3>
            <p class="ini-sis-sub" id="ini-sis-quadro-t">Dimensões da análise temporal segundo Fernand Braudel</p>
            <div class="ini-sis-rolagem" tabindex="0" role="region" aria-labelledby="ini-sis-quadro-t">
              <table class="ini-sis-tabela" aria-labelledby="ini-sis-quadro-t">
                <thead>
                  <tr><th scope="col">Critério</th><th scope="col">Curta duração</th><th scope="col">Longa duração</th></tr>
                </thead>
                <tbody>
                  <tr><th scope="row">Ritmo de mudança</th><td>Rápido e pontual, medido em dias ou meses</td><td>Muito lento, atravessando séculos</td></tr>
                  <tr><th scope="row">Foco principal</th><td>Acontecimentos políticos, batalhas e decretos</td><td>Estruturas mentais, geográficas e sociais</td></tr>
                  <tr><th scope="row">Exemplo histórico</th><td>Assinatura da Lei Áurea em 13 de maio de 1888</td><td>Permanência do racismo estrutural pós-abolição</td></tr>
                </tbody>
              </table>
            </div>
          </div>

          <div class="ini-sis-etapa">
            <h3>3. Aplicação e raciocínio</h3>
            <ol class="ini-sis-rac">
              <li><strong>1. Identificar a fonte</strong><p>Levantar tipo de documento, autor, época e suporte material.</p></li>
              <li><strong>2. Contextualizar</strong><p>Situar a fonte nas disputas sociais e políticas de seu tempo.</p></li>
              <li><strong>3. Interrogar silêncios</strong><p>Perceber quem fala, quem é omitido e qual interesse é defendido.</p></li>
              <li><strong>4. Cruzar evidências</strong><p>Confrontar diferentes fontes evitando julgamentos anacrônicos.</p></li>
            </ol>
            <p class="ini-sis-aplic"><strong>Aplicação prática:</strong> Ao verificar uma postagem viral sobre o passado nas redes sociais, rastreie a origem do documento citado e cheque se a frase foi tirada de seu contexto histórico.</p>
          </div>

          <div class="ini-sis-etapa">
            <h3>4. Revisão rápida</h3>
            <p class="ini-sis-perg">Na historiografia contemporânea, o que define a validade de uma fonte histórica?</p>
            <ol class="ini-sis-ops" type="A">
              <li><span class="ini-sis-letra" aria-hidden="true">A</span><span>Ser exclusivamente um documento escrito e assinado por autoridades estatais.</span></li>
              <li><span class="ini-sis-letra" aria-hidden="true">B</span><span>Confirmar integralmente os valores morais e políticos vigentes nos dias atuais.</span></li>
              <li class="certa"><span class="ini-sis-letra" aria-hidden="true">C</span><span>Passar pela crítica documental de autoria, contexto e intencionalidade feita pelo historiador.</span><span class="ini-sis-selo">✓ correta</span></li>
            </ol>
            <p class="ini-sis-coment"><strong>Comentário:</strong> Qualquer vestígio humano pode ser fonte, desde que submetido à crítica interna e externa sobre quem o produziu e em qual contexto.</p>
          </div>
        </div>
      </div>
      <figcaption>As quatro etapas da sistematização de HIS101, lado a lado. Na aula, cada
        etapa ocupa o quadro inteiro e você troca pelas abas; na revisão, a turma
        escolhe a alternativa e o comentário aparece em seguida.</figcaption>
    </figure>
  </div>
</section>

<!-- ---------------- como funciona ---------------- -->
<section class="ini-secao ini-como" id="como" aria-labelledby="ini-como-t">
  <div class="ini-larg">
    <div class="ini-cabeca">
      <h2 class="ini-h2" id="ini-como-t">Da escolha do assunto à folha do aluno</h2>
      <p class="ini-intro">O caminho de uma aula dentro do sistema.</p>
    </div>
    <ol class="ini-passos">
      <li>
        <div>
          <h3>Escolha a disciplina e os assuntos</h3>
          <p>Filtre por série e eixo ou busque pelo nome. Toque em “+ Aula” para levar o assunto ao roteiro.</p>
        </div>
      </li>
      <li>
        <div>
          <h3>Monte o roteiro</h3>
          <p>Ponha os assuntos na ordem da aula e reescreva os títulos com as suas palavras: é o que a turma lê no projetor.</p>
        </div>
      </li>
      <li>
        <div>
          <h3>Projete a aula, com a sistematização no fim</h3>
          <p>O slide ocupa a tela toda. Aumente a letra (A− e A+), ligue o alto contraste e avance pelas setas do teclado ou pelo celular, que vira controle remoto pelo QR code. Na barra do quadro: cronômetro, sorteio de aluno sem repetir, placar de equipes, votação e lápis para escrever no quadro.</p>
        </div>
      </li>
      <li>
        <div>
          <h3>Imprima a folha ou gere uma atividade</h3>
          <p>A folha do aluno junta os exercícios do roteiro e a síntese de cada assunto, com gabarito passo a passo no final. Em Atividades e provas, você parte de um modelo.</p>
        </div>
      </li>
    </ol>
  </div>
</section>

<!-- ---------------- o resto da rotina ---------------- -->
<section class="ini-secao ini-tambem" aria-labelledby="ini-tambem-t">
  <div class="ini-larg">
    <h2 class="ini-h2" id="ini-tambem-t">O resto da rotina também está aqui</h2>
    <dl>
      <div><dt>Turma, chamada e notas</dt><dd>Cadastre os alunos, faça a chamada e lance as notas.</dd></div>
      <div><dt>Registro de aulas e horários</dt><dd>O que foi dado em cada dia e a grade da semana.</dd></div>
      <div><dt>Materiais por assunto</dt><dd>Guarde arquivos junto do assunto e abra no projetor durante a aula.</dd></div>
      <div><dt>Atividades e provas</dt><dd>Monte listas e provas a partir da biblioteca, personalize questões e imprima a folha do aluno e o gabarito.</dd></div>
      <div><dt>Calculadora com passo a passo</dt><dd>Para Matemática: expressões, funções, matrizes, equações e estatística.</dd></div>
      <div><dt>Funciona como aplicativo</dt><dd>Instale no celular ou no computador. Se o wi-fi cair, o que já foi aberto continua. Chamada, horários e atividades precisam de internet.</dd></div>
      <div><dt>Tema claro ou escuro</dt><dd>Segue o aparelho ou a sua escolha. O quadro do projetor fica igual nos dois.</dd></div>
    </dl>
  </div>
</section>

<!-- ---------------- chamada final ---------------- -->
<section class="ini-fim" aria-labelledby="ini-fim-t">
  <div class="ini-larg">
    <div>
      <h2 class="ini-h2" id="ini-fim-t">Monte a próxima aula.</h2>
      <p class="ini-intro">Escolha os assuntos, organize o roteiro e leve para o projetor.</p>
    </div>
    <div class="ini-acoes">
      <a class="ini-botao ini-botao-principal" href="login.php">Entrar na sua conta</a>
      <?php if ($temDemo): ?>
      <form method="post" action="login.php" class="ini-demo">
        <input type="hidden" name="csrf" value="<?= h(tokenCsrf()) ?>">
        <input type="hidden" name="email" value="<?= h(DEMO_EMAIL) ?>">
        <input type="hidden" name="senha" value="<?= h(DEMO_SENHA) ?>">
        <button class="ini-botao ini-botao-sec" type="submit">Experimentar a demonstração</button>
      </form>
      <?php endif; ?>
    </div>
  </div>
</section>

</main>

<footer class="ini-rodape">
  <div class="ini-larg">
    <p><strong>Aula Viva</strong> · Matemática, Física, Química, Português, Ciências,
      Biologia, História, Filosofia e Sociologia · Alinhado à BNCC</p>
    <ul class="ini-rodape-links">
      <li><a href="login.php">Entrar</a></li>
      <?php if ($pedeConta): ?><li><a href="cadastro.php">Pedir uma conta</a></li><?php endif; ?>
    </ul>
  </div>
</footer>

<script src="assets/js/inicio.js?v=<?= VERSAO ?>"></script>
</body>
</html>
