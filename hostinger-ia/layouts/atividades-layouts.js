/* =====================================================================
   atividades-layouts.js — a folha impressa de atividades e provas
   ---------------------------------------------------------------------
   Até aqui a folha saía num formato só: título, parágrafos e um traço
   para responder. Servia, mas não ensinava nada pelo papel. Aqui ficam
   SETE layouts, cada um pensado para um jeito de aprender, todos com
   desenhos da disciplina:

     clássica     prova escolar: cabeçalho, faixa ilustrada, linhas
     ilustrada    anos iniciais: letra grande, mascote, desenhar, carinhas
     laboratório  caderno de investigação: hipótese, ferramentas, registro
     linha        linha do tempo e fichas de fonte (Humanas)
     estações     um cartão recortável por questão + registro do grupo
     trilha       jogo de revisão: cada casa do tabuleiro é uma questão
     compacta     duas colunas, para economizar papel

   "Automático" escolhe pelo tipo (prova/atividade), pela série e pela
   disciplina. O professor pode trocar no seletor "Layout da folha".

   O desenho do ASSUNTO vem do ilustracoes.js (pizza na fração, balança
   na equação, linha do tempo em História...). Lá ele é giz claro sobre
   o quadro escuro; no papel, o CSS troca as cores do giz por tinta.

   Segurança: todo texto do professor entra por textContent. Só os
   desenhos (texto FIXO deste arquivo e do ilustracoes.js, mais números
   gerados aqui) entram por innerHTML.

   Sem este arquivo (arquivo único, versão antiga em cache), o
   atividades.js continua imprimindo no formato simples de sempre.
   ===================================================================== */
(function () {
  'use strict';

  /* ------------------------------------------------------------------
     1. DESENHOS — traço em currentColor, preenchimento por classe:
        a1 = cor suave da disciplina, a2 = cor forte, a3 = amarelo,
        a4 = branco, t2 = traço na cor forte. Assim o mesmo desenho veste
        a cor de cada disciplina sem ser redesenhado.
     ------------------------------------------------------------------ */
  const NS = 'http://www.w3.org/2000/svg';
  function svg(corpo, o) {
    o = o || {};
    const pos = o.x != null ? ' x="' + o.x + '" y="' + o.y + '" width="' + o.w + '" height="' + o.h + '"' : '';
    return '<svg' + pos + ' viewBox="' + (o.vb || '0 0 64 64') + '" xmlns="' + NS + '" fill="none"'
      + ' stroke="currentColor" stroke-width="' + (o.sw || 2.5) + '" stroke-linecap="round" stroke-linejoin="round"'
      + ' aria-hidden="true" focusable="false">' + corpo + '</svg>';
  }

  const D = {
    /* Matemática */
    regua: '<g transform="rotate(-20 32 32)"><rect class="a1" x="5" y="23" width="54" height="18" rx="2"/>'
      + '<path d="M11 23v7M17 23v4M23 23v7M29 23v4M35 23v7M41 23v4M47 23v7M53 23v4"/></g>',
    compasso: '<path d="M10 58Q32 47 54 58" stroke-dasharray="3 4"/><circle class="a2" cx="32" cy="9" r="4"/>'
      + '<path d="M30 12L18 54M34 12L46 54M23 38H41M18 54l-1 4"/>',
    transferidor: '<path class="a1" d="M6 46A26 26 0 0 1 58 46Z"/><path d="M14 46A18 18 0 0 1 50 46" stroke-dasharray="2 4"/>'
      + '<path d="M32 46V22M32 46L50 30"/>',
    formas: '<path class="a1" d="M7 52L21 27L35 52Z"/><circle class="a3" cx="46" cy="19" r="10"/><rect class="a2" x="38" y="37" width="19" height="19" rx="1"/>',
    pi: '<path d="M12 22Q14 16 22 18H52M24 18V50M40 18V43Q40 50 47 49" stroke-width="5"/>',
    /* Física */
    ima: '<path class="a1" d="M13 10V34A19 19 0 0 0 51 34V10H41V34A9 9 0 0 1 23 34V10Z"/>'
      + '<rect class="a2" x="13" y="10" width="10" height="8"/><rect class="a3" x="41" y="10" width="10" height="8"/>'
      + '<path d="M18 5V2M46 5V2M10 6L7 3M54 6l3-3"/>',
    lampada: '<path class="a3" d="M32 6A16 16 0 0 0 22 35C25 38 25 41 25 44H39C39 41 39 38 42 35A16 16 0 0 0 32 6Z"/>'
      + '<path d="M25 49H39M27 54H37M28 30l4-6 4 6M8 21H3M61 21h-5M13 7l-3-3M51 7l3-3"/>',
    atomo: '<ellipse cx="32" cy="32" rx="27" ry="10"/><ellipse cx="32" cy="32" rx="27" ry="10" transform="rotate(60 32 32)"/>'
      + '<ellipse cx="32" cy="32" rx="27" ry="10" transform="rotate(-60 32 32)"/><circle class="a2" cx="32" cy="32" r="5"/>',
    pendulo: '<path d="M6 8H58M32 8V52" /><path d="M32 8V52" stroke-dasharray="3 4"/><path d="M32 8L46 46"/>'
      + '<circle class="a2" cx="47" cy="49" r="7"/><path d="M18 51Q32 60 47 58" stroke-dasharray="2 4"/>',
    onda: '<path d="M4 32Q11 10 18 32T32 32T46 32T60 32"/><path class="t2" d="M4 44Q11 30 18 44T32 44T46 44T60 44" stroke-dasharray="3 4"/>',
    /* Química */
    erlenmeyer: '<path class="a4" d="M28 6V24L12 54Q10 58 15 58H49Q54 58 52 54L36 24V6Z"/><path d="M25 6H39"/>'
      + '<path class="a2" d="M18 43H46L51 54Q52 56 49 56H15Q12 56 13 54Z"/><circle class="a4" cx="28" cy="49" r="2"/><circle class="a4" cx="37" cy="46" r="1.5"/>',
    tubo: '<path d="M23 4H41"/><path class="a4" d="M26 4V50A6 6 0 0 0 38 50V4"/><path class="a2" d="M26 32H38V50A6 6 0 0 1 26 50Z"/>',
    molecula: '<path d="M18 20L32 34L48 18M32 34V52"/><circle class="a2" cx="32" cy="34" r="8"/><circle class="a1" cx="17" cy="19" r="7"/>'
      + '<circle class="a1" cx="48" cy="17" r="7"/><circle class="a3" cx="32" cy="54" r="6"/>',
    bequer: '<path class="a4" d="M16 8V54Q16 58 20 58H44Q48 58 48 54V8"/><path d="M12 8H52"/>'
      + '<path class="a1" d="M16 30H48V54Q48 58 44 58H20Q16 58 16 54Z"/><path d="M40 16H48M42 23H48M40 30H48"/>',
    /* Biologia */
    celula: '<ellipse class="a1" cx="32" cy="32" rx="28" ry="21"/><circle class="a2" cx="26" cy="30" r="8"/><circle class="a4" cx="26" cy="30" r="2.5"/>'
      + '<ellipse class="a3" cx="45" cy="38" rx="7" ry="3.5" transform="rotate(-20 45 38)"/><path d="M38 19q3-3 6 0t6 0"/>'
      + '<circle cx="16" cy="42" r="2"/><circle cx="37" cy="47" r="1.6"/>',
    dna: '<path d="M18 4C46 16 46 24 18 32C46 40 46 48 18 60M46 4C18 16 18 24 46 32C18 40 18 48 46 60"/>'
      + '<path class="t2" d="M24 10H40M22 22H42M24 42H40M22 54H42" stroke-width="3.5"/>',
    folha: '<path class="a1" d="M9 55C9 22 30 8 57 8C57 35 42 55 9 55Z"/><path d="M9 55L44 20M23 41H35M29 35V24"/>',
    microscopio: '<path d="M14 58H52M22 58Q22 46 34 43"/><g transform="rotate(-25 31 20)"><rect class="a2" x="26" y="6" width="10" height="26" rx="2"/></g>'
      + '<path d="M38 34V45M28 45H50"/><circle class="a3" cx="44" cy="50" r="0.5"/>',
    /* Ciências */
    planeta: '<circle class="a1" cx="32" cy="32" r="16"/><ellipse cx="32" cy="32" rx="29" ry="8" transform="rotate(-18 32 32)"/>'
      + '<circle class="a3" cx="10" cy="10" r="2"/><circle class="a3" cx="54" cy="54" r="2"/>',
    lupa: '<circle class="a4" cx="26" cy="26" r="17"/><path d="M38 38L57 57" stroke-width="7"/><path d="M17 22A10 10 0 0 1 26 15"/>',
    planta: '<path class="a2" d="M19 40H45L41 58H23Z"/><path d="M32 40V22"/>'
      + '<path class="a1" d="M32 29C20 29 13 21 13 12C24 12 32 18 32 29Z"/><path class="a1" d="M32 25C43 25 51 17 51 8C40 8 32 14 32 25Z"/>',
    gota: '<path class="a1" d="M32 5C24 20 13 30 13 41A19 19 0 0 0 51 41C51 30 40 20 32 5Z"/><path d="M23 41A9 9 0 0 0 32 50"/>',
    sol: '<circle class="a3" cx="32" cy="32" r="13"/><path d="M32 4V12M32 52V60M4 32H12M52 32H60M12 12L18 18M46 46L52 52M12 52L18 46M46 18L52 12"/>',
    /* História */
    pergaminho: '<path class="a3" d="M14 10H48A6 6 0 0 1 54 16V50H20V16A6 6 0 0 0 14 10Z"/><path class="a3" d="M14 10A6 6 0 0 0 8 16V20H20"/>'
      + '<path class="a3" d="M20 50A6 6 0 0 0 26 56H52A6 6 0 0 0 54 50Z"/><path d="M26 22H46M26 30H46M26 38H40"/>',
    coluna: '<path class="a1" d="M12 9H52L47 16H17Z"/><path d="M20 16V50M28 16V50M36 16V50M44 16V50"/>'
      + '<path class="a1" d="M15 50H49V56H15Z"/><path d="M9 59H55"/>',
    ampulheta: '<path d="M15 6H49M15 58H49"/><path class="a4" d="M20 6C20 22 30 26 32 32C30 38 20 42 20 58H44C44 42 34 38 32 32C34 26 44 22 44 6Z"/>'
      + '<path class="a3" d="M24 57C26 48 30 46 32 44C34 46 38 48 40 57Z"/><path class="a3" d="M25 14H39C37 20 34 23 32 25C30 23 27 20 25 14Z"/>',
    coroa: '<path class="a3" d="M9 46L13 17L24 32L32 13L40 32L51 17L55 46Z"/><path d="M9 53H55"/><circle class="a2" cx="32" cy="38" r="3.5"/>',
    caravela: '<path class="a2" d="M7 42H57L48 54H16Z"/><path d="M32 42V7"/><path class="a4" d="M32 11L51 18L32 36Z"/>'
      + '<path class="a4" d="M32 14L15 31L32 35Z"/><path d="M3 59Q9 55 15 59T27 59T39 59T51 59T63 59"/>',
    /* Português */
    livro: '<path class="a4" d="M32 14C24 8 14 8 6 10V52C14 50 24 50 32 56C40 50 50 50 58 52V10C50 8 40 8 32 14Z"/>'
      + '<path d="M32 14V56M12 20H26M12 28H26M12 36H23M38 20H52M38 28H52M38 36H49"/>',
    lapis: '<g transform="rotate(-45 32 32)"><rect class="a3" x="12" y="26" width="32" height="12"/><path class="a1" d="M44 26L57 32L44 38Z"/>'
      + '<path class="a2" d="M53 30L57 32L53 34Z"/><rect class="a2" x="5" y="26" width="7" height="12" rx="2"/></g>',
    balao: '<path class="a1" d="M7 11H57V41H29L16 53V41H7Z"/><path d="M16 21H48M16 30H40"/>',
    letras: '<rect class="a1" x="5" y="9" width="54" height="46" rx="8"/>'
      + '<text x="32" y="44" text-anchor="middle" font-family="Georgia, serif" font-size="30" font-weight="700" fill="currentColor" stroke="none">Aa</text>',
    /* Filosofia */
    coruja: '<path class="a1" d="M14 22C14 10 20 6 32 10C44 6 50 10 50 22V44C50 54 42 58 32 58C22 58 14 54 14 44Z"/>'
      + '<path d="M14 22L10 7L22 13M50 22L54 7L42 13"/><circle class="a4" cx="24" cy="26" r="7"/><circle class="a4" cx="40" cy="26" r="7"/>'
      + '<circle cx="24" cy="26" r="2.6" fill="currentColor"/><circle cx="40" cy="26" r="2.6" fill="currentColor"/>'
      + '<path class="a3" d="M29 34L32 40L35 34Z"/><path d="M24 47q4 3 8 0t8 0"/>',
    balanca: '<path d="M32 8V54M20 58H44M10 16H54M10 16L3 36M10 16L17 36M54 16L47 36M54 16L61 36"/>'
      + '<path class="a1" d="M3 36A7 6 0 0 0 17 36Z"/><path class="a1" d="M47 36A7 6 0 0 0 61 36Z"/><circle class="a2" cx="32" cy="8" r="3.5"/>',
    interrogacao: '<circle class="a1" cx="32" cy="32" r="27"/><path d="M24 24A8 8 0 1 1 34 32Q32 34 32 40" stroke-width="4.5"/>'
      + '<circle cx="32" cy="48" r="2.8" fill="currentColor"/>',
    /* Sociologia */
    pessoas: '<circle class="a1" cx="14" cy="24" r="6"/><path class="a1" d="M3 54C3 42 8 36 14 36C18 36 21 38 23 41"/>'
      + '<circle class="a1" cx="50" cy="24" r="6"/><path class="a1" d="M61 54C61 42 56 36 50 36C46 36 43 38 41 41"/>'
      + '<circle class="a2" cx="32" cy="17" r="7.5"/><path class="a2" d="M19 56C19 39 25 31 32 31C39 31 45 39 45 56Z"/>',
    predios: '<rect class="a1" x="6" y="26" width="16" height="32"/><rect class="a2" x="24" y="9" width="18" height="49"/><rect class="a1" x="44" y="32" width="14" height="26"/>'
      + '<path d="M3 58H61M10 32h3M16 32h3M10 40h3M16 40h3M10 48h3M16 48h3M48 38h3M48 46h3"/>'
      + '<path class="t2" d="M29 17h2M35 17h2M29 25h2M35 25h2M29 33h2M35 33h2M29 41h2M35 41h2"/>',
    globo: '<circle class="a1" cx="32" cy="32" r="25"/><ellipse cx="32" cy="32" rx="10" ry="25"/><path d="M7 32H57M11 19H53M11 45H53"/>',
    megafone: '<path class="a2" d="M9 25H20L46 11V53L20 39H9Z"/><path d="M20 39L24 53H30L28 41M52 24Q58 32 52 40M56 18Q64 32 56 46"/>',
    /* geral */
    estrela: '<path class="a3" d="M32 5L39 23H58L43 35L49 55L32 43L15 55L21 35L6 23H25Z"/>',
    trofeu: '<path class="a3" d="M18 7H46V21A14 14 0 0 1 18 21Z"/><path d="M18 11H8Q8 26 20 28M46 11H56Q56 26 44 28M32 35V46"/>'
      + '<path class="a2" d="M22 56H42L40 46H24Z"/>',
    bandeira: '<path d="M16 59V5"/><path class="a2" d="M16 7H50L42 18L50 29H16Z"/>',
    tesoura: '<circle cx="12" cy="14" r="7"/><circle cx="12" cy="50" r="7"/><path d="M18 18L58 46M18 46L58 18"/>',
    dado: '<rect class="a4" x="8" y="8" width="48" height="48" rx="9"/><circle cx="20" cy="20" r="3.5" fill="currentColor"/>'
      + '<circle cx="32" cy="32" r="3.5" fill="currentColor"/><circle cx="44" cy="44" r="3.5" fill="currentColor"/>',
    prancheta: '<rect class="a1" x="10" y="8" width="44" height="52" rx="4"/><rect class="a2" x="22" y="4" width="20" height="9" rx="3"/>'
      + '<path d="M18 24H46M18 33H46M18 42H38"/>'
  };

  /* O mascote: Vivi, um lápis que acena. Aparece na folha ilustrada e,
     pequeno, no rodapé das outras. */
  const MASCOTE = svg(
    '<path class="m-pele" d="M38 126L60 154L82 126Z"/><path d="M54 146L60 154L66 146Z" fill="currentColor"/>'
    + '<rect class="a3" x="38" y="44" width="44" height="82" rx="4"/><path d="M53 46V124M67 46V124" stroke-opacity=".35"/>'
    + '<rect class="m-rosa" x="38" y="20" width="44" height="22" rx="7"/><rect class="a4" x="36" y="38" width="48" height="9" rx="2"/>'
    + '<circle cx="51" cy="72" r="4.2" fill="currentColor"/><circle cx="69" cy="72" r="4.2" fill="currentColor"/>'
    + '<circle cx="52.4" cy="70.6" r="1.3" fill="#fff" stroke="none"/><circle cx="70.4" cy="70.6" r="1.3" fill="#fff" stroke="none"/>'
    + '<circle cx="45" cy="84" r="4" class="m-boch" stroke="none"/><circle cx="75" cy="84" r="4" class="m-boch" stroke="none"/>'
    + '<path d="M51 85Q60 95 69 85"/>'
    + '<path d="M38 92Q22 90 15 74"/><circle class="a4" cx="13" cy="69" r="6"/><path d="M8 60l-3-4M14 58v-5M20 60l3-4" class="t2"/>'
    + '<path d="M82 94Q96 100 99 113"/><circle class="a4" cx="100" cy="117" r="6"/>',
    {vb: '0 0 120 160', sw: 3}
  );

  const CARA = {
    feliz: 'M15 29Q24 38 33 29', meio: 'M16 31H32', duvida: 'M16 33Q24 27 32 33'
  };
  const cara = tipo => svg('<circle class="a3" cx="24" cy="24" r="20"/><circle cx="17" cy="20" r="2.6" fill="currentColor"/>'
    + '<circle cx="31" cy="20" r="2.6" fill="currentColor"/><path d="' + CARA[tipo] + '"/>', {vb: '0 0 48 48'});

  /* As ferramentas de cada disciplina: nome do desenho e legenda. */
  const KITS = {
    mat: {nome: 'Matemática', ic: [['regua', 'Régua'], ['compasso', 'Compasso'], ['transferidor', 'Transferidor'], ['formas', 'Formas'], ['pi', 'Número π']]},
    fis: {nome: 'Física', ic: [['ima', 'Ímã'], ['lampada', 'Lâmpada'], ['atomo', 'Átomo'], ['pendulo', 'Pêndulo'], ['onda', 'Onda']]},
    qui: {nome: 'Química', ic: [['erlenmeyer', 'Erlenmeyer'], ['tubo', 'Tubo de ensaio'], ['molecula', 'Molécula'], ['bequer', 'Béquer']]},
    bio: {nome: 'Biologia', ic: [['celula', 'Célula'], ['dna', 'DNA'], ['folha', 'Folha'], ['microscopio', 'Microscópio']]},
    cie: {nome: 'Ciências', ic: [['planeta', 'Planeta'], ['lupa', 'Lupa'], ['planta', 'Planta'], ['gota', 'Água'], ['sol', 'Sol']]},
    his: {nome: 'História', ic: [['pergaminho', 'Documento'], ['coluna', 'Coluna antiga'], ['ampulheta', 'Ampulheta'], ['coroa', 'Coroa'], ['caravela', 'Caravela']]},
    por: {nome: 'Português', ic: [['livro', 'Livro'], ['lapis', 'Lápis'], ['balao', 'Balão de fala'], ['letras', 'Letras']]},
    fil: {nome: 'Filosofia', ic: [['coruja', 'Coruja'], ['lampada', 'Ideia'], ['balanca', 'Balança'], ['interrogacao', 'Pergunta']]},
    soc: {nome: 'Sociologia', ic: [['pessoas', 'Pessoas'], ['predios', 'Cidade'], ['globo', 'Mundo'], ['megafone', 'Megafone']]},
    geral: {nome: 'Atividade', ic: [['lapis', 'Lápis'], ['livro', 'Livro'], ['lampada', 'Ideia'], ['estrela', 'Estrela']]}
  };

  /* ------------------------------------------------------------------
     2. OS LAYOUTS — nome e explicação para o seletor
     ------------------------------------------------------------------ */
  const LAYOUTS = [
    ['auto', 'Automático (pela disciplina e série)', 'Escolhe o layout pelo tipo, pela disciplina e pela série: ilustrada nos anos iniciais, clássica nas provas, laboratório em Ciências da Natureza, linha do tempo em Humanas, estações em Português e trilha em Matemática.'],
    ['classica', 'Prova clássica', 'Cabeçalho escolar completo, faixa ilustrada da disciplina, o desenho do assunto para observar e linhas para responder.'],
    ['ilustrada', 'Ilustrada (anos iniciais)', 'Letra grande, mascote explicando, cartões coloridos, espaço para desenhar e carinhas de autoavaliação.'],
    ['laboratorio', 'Caderno de investigação', 'Pergunta e hipótese, ferramentas desenhadas, etapas da investigação, quadro de registro e conclusão.'],
    ['linha', 'Linha do tempo e fontes', 'As questões viram marcos de uma linha do tempo, cada uma numa ficha de fonte, e um quadro de mudanças e permanências fecha a folha.'],
    ['estacoes', 'Estações recortáveis', 'Um cartão por questão, com linha de corte, para rodar em grupos, e uma ficha de registro do grupo.'],
    ['trilha', 'Trilha (jogo de revisão)', 'Um tabuleiro desenhado em que cada casa é uma questão. Joga-se com dado, em duplas ou equipes.'],
    ['compacta', 'Compacta em duas colunas', 'Faixa ilustrada pequena e questões em duas colunas, para economizar papel.']
  ];

  /* ------------------------------------------------------------------
     3. AJUDANTES
     ------------------------------------------------------------------ */
  function el(tag, cls, txt) {
    const e = document.createElement(tag);
    if (cls) e.className = cls;
    if (txt != null) e.textContent = String(txt);
    return e;
  }
  /* Só para desenhos fixos (ver o aviso de segurança no topo). */
  function arte(html, cls) {
    const d = el('div', cls);
    d.innerHTML = html;
    return d;
  }
  function icone(nome, cls) {
    return arte(svg(D[nome] || D.estrela), 'al-ic' + (cls ? ' ' + cls : ''));
  }
  function chave(t) {
    return String(t || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
  }
  function pontos(q) {
    const n = Number(q.pontos) || 0;
    return n.toLocaleString('pt-BR', {maximumFractionDigits: 2}) + (n === 1 ? ' ponto' : ' pontos');
  }
  function totalPontos(m) {
    return m.questoes.reduce((s, q) => s + (Number(q.pontos) || 0), 0);
  }
  function linhas(n, cls) {
    const d = el('div', 'al-linhas' + (cls ? ' ' + cls : ''));
    for (let i = 0; i < n; i++) d.append(el('span'));
    return d;
  }
  /* Quantas linhas: pergunta aberta (com critérios ou resposta longa)
     pede mais espaço; resposta curta, de conta, pede menos. */
  function nLinhas(q, fator) {
    const r = String(q.resposta || '');
    let n = /^crit[eé]rios/i.test(r) || r.length > 140 ? 7 : r.length > 60 ? 5 : 3;
    n = Math.max(2, Math.round(n * (fator || 1)));
    return n;
  }
  function pedeDesenho(q) {
    return /desenh|esquema|represent|ilustr|mapa|diagrama|gr[aá]fico/i.test(String(q.enunciado || ''));
  }
  function caixaDesenho(rotulo) {
    const c = el('div', 'al-desenho');
    c.append(icone('lapis', 'al-desenho-ic'), el('span', 'al-desenho-rot', rotulo || 'Espaço para desenho, esquema ou cálculo'));
    return c;
  }
  function campo(rot, valor, cls) {
    const c = el('div', 'al-campo' + (cls ? ' ' + cls : ''));
    c.append(el('span', 'al-campo-rot', rot), el('span', 'al-campo-val', valor || ''));
    return c;
  }
  function tabelaVazia(cabecalhos, nLinhasT, cls) {
    const t = el('table', 'al-tabela' + (cls ? ' ' + cls : ''));
    const th = el('thead'), tr = el('tr');
    cabecalhos.forEach(h => tr.append(el('th', null, h)));
    th.append(tr);
    const tb = el('tbody');
    for (let i = 0; i < nLinhasT; i++) {
      const l = el('tr');
      cabecalhos.forEach(() => l.append(el('td')));
      tb.append(l);
    }
    t.append(th, tb);
    return t;
  }

  /* ------------------------------------------------------------------
     4. O CONTEXTO — de que disciplina, série e assunto é o material
     O material salvo guarda o "tema" (título do assunto) e a série, não
     o código: o assunto é achado de volta pelo título.
     ------------------------------------------------------------------ */
  function acharItem(m) {
    if (typeof ITENS === 'undefined' || !Array.isArray(ITENS)) return null;
    const tema = String(m.tema || '');
    if (!tema) return null;
    return ITENS.find(x => x.titulo === tema && (!m.serie || x.serie === m.serie))
      || ITENS.find(x => x.titulo === tema) || null;
  }
  function discDe(item) {
    if (!item) return 'geral';
    if (typeof disciplinaDe === 'function') {
      try { const d = disciplinaDe(item); if (d && d.id && KITS[d.id]) return d.id; } catch (e) { /* segue */ }
    }
    return KITS[item.disc] ? item.disc : 'mat';
  }
  function familiaDe(item, disc) {
    if (!item) return null;
    const dd = typeof DISCIPLINAS !== 'undefined' && DISCIPLINAS ? DISCIPLINAS[disc] : null;
    const vale = f => disc === 'mat' || !dd || !Array.isArray(dd.familias) || dd.familias.includes(f);
    let f = null;
    if (item.voz && item.voz.familia) f = item.voz.familia;
    if (!f && typeof FAMILIAS_DIDATICAS !== 'undefined' && Array.isArray(FAMILIAS_DIDATICAS)) {
      const k = chave(item.titulo + ' ' + (item.texto || ''));
      const achou = FAMILIAS_DIDATICAS.find(x => x && x.casa instanceof RegExp && x.casa.test(k));
      if (achou) f = achou.id;
    }
    if (f && !vale(f)) f = null;
    if (!f && dd && dd.familiaNeutra) f = dd.familiaNeutra;
    return f;
  }
  function dadoProfessor(k) {
    try { return typeof PROFESSOR !== 'undefined' && PROFESSOR && PROFESSOR[k] ? String(PROFESSOR[k]) : ''; }
    catch (e) { return ''; }
  }
  function contexto(m, professor) {
    const item = acharItem(m);
    const disc = discDe(item);
    return {
      m, professor, item, disc, kit: KITS[disc] || KITS.geral,
      serie: m.serie || (item && item.serie) || '',
      escola: dadoProfessor('escola'), prof: dadoProfessor('nome'),
      familia: familiaDe(item, disc)
    };
  }
  function anosIniciais(serie) { return /^[1-5]º ano/.test(serie || ''); }
  function automatico(ctx) {
    if (anosIniciais(ctx.serie)) return 'ilustrada';
    if (ctx.m.tipo === 'prova') return ctx.m.questoes.length > 12 ? 'compacta' : 'classica';
    if (['cie', 'fis', 'qui', 'bio'].includes(ctx.disc)) return 'laboratorio';
    if (['his', 'fil', 'soc'].includes(ctx.disc)) return 'linha';
    if (ctx.disc === 'por') return 'estacoes';
    if (ctx.disc === 'mat') return 'trilha';
    return 'classica';
  }

  /* O desenho do assunto, pelo ilustracoes.js. Sem família ou sem o
     arquivo: nenhum desenho — melhor nenhum do que um que não tem a ver. */
  function desenhoAssunto(ctx) {
    if (typeof ilustracaoDe !== 'function' || !ctx.familia) return null;
    let s = null;
    try { s = ilustracaoDe(ctx.familia); } catch (e) { s = null; }
    if (!s) return null;
    const d = arte(s, 'al-ilus');
    d.querySelectorAll('[data-il-vivo]').forEach(x => x.removeAttribute('data-il-vivo'));
    return d;
  }

  /* ------------------------------------------------------------------
     5. PEÇAS COMUNS
     ------------------------------------------------------------------ */
  function folhaBase(ctx, id) {
    const f = el('div', 'al-folha al-' + id + ' al-d-' + ctx.disc + (ctx.professor ? ' al-prof' : ''));
    if (ctx.professor) f.append(el('p', 'al-fita-prof', 'Versão do professor · gabarito, critérios e planejamento · não entregar à turma'));
    return f;
  }
  function faixa(ctx, cls) {
    const fx = el('div', 'al-faixa' + (cls ? ' ' + cls : ''));
    const txt = el('div', 'al-faixa-txt');
    txt.append(el('p', 'al-disc', ctx.kit.nome + (ctx.serie ? ' · ' + ctx.serie : '') + ' · ' + (ctx.m.tipo === 'prova' ? 'Prova' : 'Atividade')),
      el('h1', 'al-titulo', ctx.m.titulo));
    const ics = el('div', 'al-faixa-ics');
    ctx.kit.ic.slice(0, 4).forEach(([n]) => ics.append(icone(n)));
    fx.append(txt, ics);
    if (ctx.m.tipo === 'prova' || !cls || cls.indexOf('al-faixa-mini') < 0) {
      const tot = totalPontos(ctx.m).toLocaleString('pt-BR', {maximumFractionDigits: 2});
      const selo = el('div', 'al-selo');
      selo.append(el('span', 'al-selo-rot', ctx.m.tipo === 'prova' ? 'Nota' : 'Visto'),
        el('span', 'al-selo-val', ctx.m.tipo === 'prova' ? '_____ / ' + tot : ''));
      fx.append(selo);
    }
    return fx;
  }
  function camposEscola(ctx, cls) {
    const g = el('div', 'al-campos' + (cls ? ' ' + cls : ''));
    g.append(campo('Escola', ctx.escola, 'al-c7'), campo('Professor(a)', ctx.prof, 'al-c5'),
      campo('Aluno(a)', '', 'al-c7'), campo('Turma', ctx.m.turma, 'al-c2'), campo('Data', '____/____/______', 'al-c3'));
    return g;
  }
  function questao(ctx, q, i, o) {
    o = o || {};
    const a = el('article', 'al-q' + (o.cls ? ' ' + o.cls : ''));
    const cab = el('div', 'al-q-cab');
    if (o.icone) cab.append(icone(o.icone, 'al-q-ic'));
    cab.append(el('span', 'al-q-num', String(i + 1)));
    if (o.rotulo) cab.append(el('span', 'al-q-rot', o.rotulo));
    cab.append(el('span', 'al-q-pts', pontos(q)));
    a.append(cab, el('p', 'al-q-enun', q.enunciado));
    if (ctx.professor) {
      const g = el('div', 'al-gab');
      g.append(el('strong', null, 'Resposta esperada / critérios'), el('p', null, q.resposta));
      a.append(g);
    } else {
      if (!o.semDesenho && (o.desenho || pedeDesenho(q))) a.append(caixaDesenho(o.desenhoRot));
      a.append(linhas(nLinhas(q, o.fator), o.linhasCls));
    }
    return a;
  }
  function blocoInstrucoes(ctx, titulo, cls) {
    if (!String(ctx.m.instrucoes || '').trim()) return null;
    const b = el('div', 'al-instr' + (cls ? ' ' + cls : ''));
    b.append(el('h2', 'al-h2', titulo || 'Orientações'), el('p', null, ctx.m.instrucoes));
    return b;
  }
  function observe(ctx, legenda) {
    const d = desenhoAssunto(ctx);
    if (!d) return null;
    const fig = el('figure', 'al-observe');
    fig.append(d, el('figcaption', null, legenda || 'Observe: a ideia do assunto em desenho.'));
    return fig;
  }
  function planejamento(ctx) {
    if (!ctx.professor) return null;
    const s = el('section', 'al-plan');
    s.append(el('h2', 'al-h2', 'Planejamento do professor'));
    [['Objetivos de aprendizagem', 'objetivos'], ['Etapas, tempo e recursos', 'etapas'],
     ['Rubrica e critérios de correção', 'criterios'], ['Adaptações e aprofundamento', 'adaptacoes']].forEach(([t, k]) => {
      if (String(ctx.m[k] || '').trim()) {
        const c = el('div', 'al-plan-bloco');
        c.append(el('h3', null, t), el('p', null, ctx.m[k]));
        s.append(c);
      }
    });
    return s;
  }
  function rodape(ctx, frase) {
    const r = el('footer', 'al-rodape');
    r.append(arte(MASCOTE, 'al-rodape-masc'), el('p', null, frase));
    return r;
  }
  function anexar(pai, ...filhos) { filhos.forEach(f => { if (f) pai.append(f); }); }

  /* ------------------------------------------------------------------
     6. OS SETE LAYOUTS
     ------------------------------------------------------------------ */
  const MONTA = {

    /* PROVA CLÁSSICA — o formato que a escola reconhece, com desenho */
    classica(ctx) {
      const f = folhaBase(ctx, 'classica');
      const cab = el('header', 'al-cab');
      cab.append(faixa(ctx), camposEscola(ctx));
      f.append(cab);
      const intro = el('div', 'al-intro');
      anexar(intro, blocoInstrucoes(ctx), observe(ctx));
      if (intro.childNodes.length) f.append(intro);
      ctx.m.questoes.forEach((q, i) => f.append(questao(ctx, q, i)));
      anexar(f, planejamento(ctx),
        rodape(ctx, ctx.m.tipo === 'prova' ? 'Boa prova! Antes de entregar, releia cada resposta.' : 'Bom trabalho! Releia suas respostas antes de entregar.'));
      return f;
    },

    /* ILUSTRADA — anos iniciais: o mascote conversa com a criança */
    ilustrada(ctx) {
      const f = folhaBase(ctx, 'ilustrada');
      const topo = el('header', 'al-kid-topo');
      const balao = el('div', 'al-kid-balao');
      balao.append(el('p', 'al-disc', ctx.kit.nome + (ctx.serie ? ' · ' + ctx.serie : '')), el('h1', 'al-titulo', ctx.m.titulo));
      if (String(ctx.m.instrucoes || '').trim()) balao.append(el('p', 'al-kid-instr', ctx.m.instrucoes));
      topo.append(arte(MASCOTE, 'al-kid-masc'), balao);
      f.append(topo);
      const campos = el('div', 'al-campos al-kid-campos');
      campos.append(campo('Meu nome', '', 'al-c7'), campo('Turma', ctx.m.turma, 'al-c2'), campo('Data', '___/___', 'al-c3'));
      f.append(campos);
      const obs = observe(ctx, 'Olhe o desenho com atenção. Ele ajuda a pensar!');
      if (obs) f.append(obs);
      const ics = ctx.kit.ic;
      ctx.m.questoes.forEach((q, i) => {
        f.append(questao(ctx, q, i, {
          cls: 'al-kid-card al-kid-c' + (i % 4), icone: ics[i % ics.length][0],
          desenho: i % 2 === 1, desenhoRot: 'Desenhe aqui', fator: 0.7, linhasCls: 'al-linhas-kid'
        }));
      });
      if (!ctx.professor) {
        const av = el('section', 'al-autoav');
        av.append(el('h2', 'al-h2', 'Como eu me senti nesta atividade?'));
        const g = el('div', 'al-autoav-g');
        [['feliz', 'Entendi tudo!'], ['meio', 'Entendi um pouco'], ['duvida', 'Preciso de ajuda']].forEach(([t, r]) => {
          const c = el('div', 'al-autoav-op');
          c.append(arte(cara(t), 'al-cara'), el('span', 'al-marca'), el('span', null, r));
          g.append(c);
        });
        av.append(g);
        f.append(av);
      }
      anexar(f, planejamento(ctx));
      return f;
    },

    /* CADERNO DE INVESTIGAÇÃO — o método científico no papel */
    laboratorio(ctx) {
      const f = folhaBase(ctx, 'laboratorio');
      const cab = el('header', 'al-cab');
      cab.append(faixa(ctx, 'al-faixa-lab'), camposEscola(ctx));
      f.append(cab);
      anexar(f, blocoInstrucoes(ctx, 'Antes de começar'));
      if (!ctx.professor) {
        const ph = el('div', 'al-lab-duo');
        const p1 = el('section', 'al-quadro');
        p1.append(el('h2', 'al-h2', '1. Pergunta de investigação'), el('p', 'al-sub', 'O que eu quero descobrir sobre ' + (ctx.m.tema || 'este assunto') + '?'), linhas(2));
        const p2 = el('section', 'al-quadro');
        p2.append(el('h2', 'al-h2', '2. Minha hipótese'), el('p', 'al-sub', 'Eu acho que… porque…'), linhas(2));
        ph.append(p1, p2);
        f.append(ph);
      }
      const ferr = el('section', 'al-quadro al-ferr');
      ferr.append(el('h2', 'al-h2', (ctx.professor ? '' : '3. ') + 'Ferramentas do cientista'));
      const g = el('div', 'al-ferr-g');
      ctx.kit.ic.forEach(([n, r]) => { const c = el('div', 'al-ferr-i'); c.append(icone(n), el('span', null, r)); g.append(c); });
      ferr.append(g);
      if (!ctx.professor) ferr.append(el('p', 'al-sub', 'Outros materiais que vou usar: ________________________________________________'));
      f.append(ferr);
      const obs = observe(ctx, 'Observe e descreva: o que este esquema mostra?');
      if (obs) { const o = el('section', 'al-quadro al-obs-lab'); o.append(obs); if (!ctx.professor) o.append(linhas(2)); f.append(o); }
      f.append(el('h2', 'al-h2 al-sep', (ctx.professor ? '' : '4. ') + 'Etapas da investigação'));
      ctx.m.questoes.forEach((q, i) => f.append(questao(ctx, q, i, {rotulo: 'Etapa', icone: 'prancheta'})));
      if (!ctx.professor) {
        const reg = el('section', 'al-quadro');
        reg.append(el('h2', 'al-h2', '5. Quadro de registro'), tabelaVazia(['O que fiz', 'O que observei', 'Dado ou medida', 'O que isso indica'], 4));
        const con = el('section', 'al-quadro');
        con.append(el('h2', 'al-h2', '6. Conclusão'), el('p', 'al-sub', 'Minha hipótese se confirmou? Que evidências tenho?'), linhas(3),
          el('p', 'al-sub', 'O que eu ainda quero saber:'), linhas(2));
        f.append(reg, con);
      }
      anexar(f, planejamento(ctx), rodape(ctx, 'Cientista registra tudo: até o que deu errado ensina.'));
      return f;
    },

    /* LINHA DO TEMPO E FONTES — Humanas: questões como marcos */
    linha(ctx) {
      const f = folhaBase(ctx, 'linha');
      const cab = el('header', 'al-cab');
      cab.append(faixa(ctx, 'al-faixa-perg'), camposEscola(ctx));
      f.append(cab);
      anexar(f, blocoInstrucoes(ctx, 'Como ler esta folha', 'al-instr-perg'));
      f.append(arte(linhaDoTempo(ctx.m.questoes.length, ctx), 'al-tempo'));
      anexar(f, observe(ctx));
      const fichas = {
        his: ['Quando?', 'Onde?', 'Quem?'], fil: ['Pensador(a)', 'Ideia central', 'Exemplo'],
        soc: ['Grupo social', 'Lugar', 'Evidência']
      }[ctx.disc] || ['Ideia', 'Exemplo', 'Evidência'];
      ctx.m.questoes.forEach((q, i) => {
        const a = questao(ctx, q, i, {rotulo: 'Marco', icone: 'pergaminho', cls: 'al-ficha'});
        if (!ctx.professor) {
          const lado = el('div', 'al-ficha-lado');
          fichas.forEach(r => lado.append(campo(r, '')));
          a.insertBefore(lado, a.querySelector('.al-linhas'));
        }
        f.append(a);
      });
      if (!ctx.professor) {
        const par = {
          his: ['O que mudou', 'O que permaneceu'], fil: ['Argumento a favor', 'Argumento contra'],
          soc: ['Causas', 'Consequências']
        }[ctx.disc] || ['Antes', 'Depois'];
        const q = el('section', 'al-quadro');
        q.append(el('h2', 'al-h2', par[0] + ' × ' + par[1]), tabelaVazia(par, 4, 'al-tabela-duo'));
        f.append(q);
      }
      anexar(f, planejamento(ctx), rodape(ctx, 'Toda fonte tem autor, época e intenção. Pergunte sempre: quem disse, quando e por quê?'));
      return f;
    },

    /* ESTAÇÕES RECORTÁVEIS — um cartão por questão */
    estacoes(ctx) {
      const f = folhaBase(ctx, 'estacoes');
      const cab = el('header', 'al-cab');
      cab.append(faixa(ctx), camposEscola(ctx));
      f.append(cab);
      const ins = el('div', 'al-instr');
      ins.append(el('h2', 'al-h2', 'Como funciona'),
        el('p', null, (ctx.professor ? '' : 'Recorte os cartões na linha tracejada. Cada grupo começa numa estação e troca ao sinal do professor. ')
          + String(ctx.m.instrucoes || '')));
      f.append(ins);
      const grade = el('div', 'al-cartoes');
      const ics = ctx.kit.ic;
      ctx.m.questoes.forEach((q, i) => {
        const c = questao(ctx, q, i, {cls: 'al-cartao', rotulo: 'Estação', icone: ics[i % ics.length][0], fator: 0.6});
        c.prepend(icone('tesoura', 'al-tesoura'));
        grade.append(c);
      });
      f.append(grade);
      if (!ctx.professor) {
        const reg = el('section', 'al-quadro');
        reg.append(el('h2', 'al-h2', 'Registro do grupo'));
        const t = tabelaVazia(['Estação', 'O que descobrimos', 'Nossa dúvida'], 0, 'al-tabela-est');
        const tb = t.querySelector('tbody');
        ctx.m.questoes.forEach((_, i) => {
          const tr = el('tr');
          tr.append(el('td', 'al-td-num', String(i + 1)), el('td'), el('td'));
          tb.append(tr);
        });
        reg.append(t, campo('Integrantes do grupo', ''));
        f.append(reg);
      }
      anexar(f, planejamento(ctx));
      return f;
    },

    /* TRILHA — tabuleiro de revisão */
    trilha(ctx) {
      const f = folhaBase(ctx, 'trilha');
      const cab = el('header', 'al-cab');
      cab.append(faixa(ctx), camposEscola(ctx));
      f.append(cab);
      const regras = el('div', 'al-instr al-regras');
      regras.append(icone('dado', 'al-regras-ic'));
      const rt = el('div');
      rt.append(el('h2', 'al-h2', 'Como jogar'),
        el('p', null, 'Em duplas ou equipes, joguem o dado e andem as casas. Respondam a questão da casa onde pararem: acertou, fica; errou, volta uma casa. Casa com estrela: escolham qualquer questão ainda não respondida. Ganha quem chegar primeiro ao troféu.'));
      if (String(ctx.m.instrucoes || '').trim()) rt.append(el('p', 'al-sub', ctx.m.instrucoes));
      regras.append(rt);
      f.append(regras);
      f.append(arte(tabuleiro(ctx.m.questoes.length, ctx), 'al-tabuleiro'));
      const lista = el('div', 'al-casas al-colunas');
      ctx.m.questoes.forEach((q, i) => lista.append(questao(ctx, q, i, {rotulo: 'Casa', fator: 0.6, semDesenho: true})));
      f.append(lista);
      anexar(f, planejamento(ctx), rodape(ctx, 'Errar faz parte do jogo: quem volta uma casa aprende o caminho.'));
      return f;
    },

    /* COMPACTA — duas colunas */
    compacta(ctx) {
      const f = folhaBase(ctx, 'compacta');
      const cab = el('header', 'al-cab');
      cab.append(faixa(ctx, 'al-faixa-mini'), camposEscola(ctx));
      f.append(cab);
      anexar(f, blocoInstrucoes(ctx, 'Orientações', 'al-instr-mini'));
      const col = el('div', 'al-colunas');
      ctx.m.questoes.forEach((q, i) => col.append(questao(ctx, q, i, {fator: 0.6})));
      f.append(col);
      anexar(f, planejamento(ctx));
      return f;
    }
  };

  /* A linha do tempo: um marco numerado por questão, até 8 por fileira. */
  function linhaDoTempo(n) {
    const porFila = Math.min(8, Math.max(1, n));
    const filas = Math.ceil(n / porFila);
    const W = 640, H = 92 * filas + 10;
    let s = '';
    for (let fl = 0; fl < filas; fl++) {
      const y = 50 + fl * 92;
      const ini = fl * porFila, fim = Math.min(n, ini + porFila);
      s += '<path d="M70 ' + y + 'H' + (W - 30) + '" stroke-width="4"/><path d="M' + (W - 42) + ' ' + (y - 9) + 'L' + (W - 28) + ' ' + y + 'L' + (W - 42) + ' ' + (y + 9) + '" stroke-width="4"/>';
      s += svg(D.ampulheta, {x: 6, y: y - 28, w: 52, h: 52});
      const passo = (W - 150) / Math.max(1, (fim - ini - 1) || 1);
      for (let k = ini; k < fim; k++) {
        const x = (fim - ini === 1) ? (W / 2) : 100 + (k - ini) * passo;
        s += '<path d="M' + x + ' ' + (y - 24) + 'V' + (y + 24) + '" stroke-dasharray="3 4" stroke-width="1.5"/>'
          + '<circle class="a2" cx="' + x + '" cy="' + y + '" r="15"/>'
          + '<text x="' + x + '" y="' + (y + 5.5) + '" text-anchor="middle" font-size="15" font-weight="700" fill="#fff" stroke="none" font-family="Arial, sans-serif">' + (k + 1) + '</text>'
          + '<text x="' + x + '" y="' + (y + 40) + '" text-anchor="middle" font-size="11" fill="currentColor" stroke="none" font-family="Arial, sans-serif">Marco ' + (k + 1) + '</text>'
          + '<path d="M' + (x - 14) + ' ' + (y - 34) + 'H' + (x + 14) + '" stroke-width="1.5"/>';
      }
    }
    return svg(s, {vb: '0 0 ' + W + ' ' + H, sw: 2.5});
  }

  /* O tabuleiro: casas em zigue-zague, 5 por fileira, da bandeira ao troféu.
     Toda 4ª casa ganha estrela (curinga). */
  function tabuleiro(n, ctx) {
    const porFila = 5, R = 30, DX = 112, DY = 96, X0 = 120, Y0 = 70;
    const filas = Math.ceil(n / porFila);
    const pos = [];
    for (let i = 0; i < n; i++) {
      const fl = Math.floor(i / porFila), c = i % porFila;
      const col = fl % 2 === 0 ? c : porFila - 1 - c;
      pos.push([X0 + col * DX, Y0 + fl * DY]);
    }
    const W = 700, H = Y0 + (filas - 1) * DY + 80;
    let s = '';
    // o caminho por baixo das casas
    if (pos.length > 1) s += '<path d="M' + pos.map(p => p.join(' ')).join(' L') + '" stroke-width="14" stroke-opacity=".18" class="t2"/>';
    s += '<path d="M' + pos.map(p => p.join(' ')).join(' L') + '" stroke-width="2" stroke-dasharray="4 6"/>';
    // largada e chegada
    s += svg(D.bandeira, {x: 18, y: Y0 - 34, w: 60, h: 60}) + '<text x="48" y="' + (Y0 + 42) + '" text-anchor="middle" font-size="12" font-weight="700" fill="currentColor" stroke="none" font-family="Arial, sans-serif">INÍCIO</text>';
    const ult = pos[pos.length - 1];
    const ultFila = Math.floor((n - 1) / porFila);
    const tx = ultFila % 2 === 0 ? Math.min(W - 70, ult[0] + 70) : Math.max(10, ult[0] - 130);
    s += svg(D.trofeu, {x: tx, y: ult[1] - 34, w: 60, h: 60}) + '<text x="' + (tx + 30) + '" y="' + (ult[1] + 42) + '" text-anchor="middle" font-size="12" font-weight="700" fill="currentColor" stroke="none" font-family="Arial, sans-serif">CHEGADA</text>';
    pos.forEach(([x, y], i) => {
      const estrela = (i + 1) % 4 === 0;
      s += '<circle class="' + (estrela ? 'a3' : i % 2 ? 'a1' : 'a4') + '" cx="' + x + '" cy="' + y + '" r="' + R + '" stroke-width="3"/>';
      if (estrela) s += svg(D.estrela, {x: x + 12, y: y - 44, w: 26, h: 26});
      s += '<text x="' + x + '" y="' + (y + 8) + '" text-anchor="middle" font-size="24" font-weight="700" fill="currentColor" stroke="none" font-family="Arial, sans-serif">' + (i + 1) + '</text>';
    });
    // desenhos da disciplina nas margens do tabuleiro
    const ics = ctx.kit.ic;
    for (let fl = 0; fl < filas; fl++) {
      const nome = ics[fl % ics.length][0];
      const lado = fl % 2 === 0 ? W - 64 : 8;
      if (fl > 0 || n > porFila) s += svg(D[nome], {x: lado, y: Y0 + fl * DY - 24, w: 48, h: 48});
    }
    return svg(s, {vb: '0 0 ' + W + ' ' + H, sw: 2.5});
  }

  /* ------------------------------------------------------------------
     7. ENTRADA — o atividades.js chama imprimirComLayout(material, prof)
     ------------------------------------------------------------------ */
  function montarFolha(m, professor, id) {
    const ctx = contexto(m, professor);
    let escolhido = MONTA[id] ? id : automatico(ctx);
    return MONTA[escolhido](ctx);
  }
  function layoutEscolhido() {
    const s = document.getElementById('atv-layout');
    return s ? s.value : 'auto';
  }
  function imprimirComLayout(m, professor) {
    const folha = document.getElementById('folha');
    if (!folha || !m || !Array.isArray(m.questoes)) return false;
    folha.replaceChildren(montarFolha(m, professor, layoutEscolhido()));
    folha.hidden = false;
    document.body.classList.add('imprimindo-folha', 'imprimindo-al');
    try { window.print(); }
    finally {
      document.body.classList.remove('imprimindo-folha', 'imprimindo-al');
      folha.hidden = true;
    }
    return true;
  }

  /* O seletor "Layout da folha": guarda a última escolha no aparelho. */
  function prepararSeletor() {
    const sel = document.getElementById('atv-layout');
    if (!sel || sel.options.length) return;
    const desc = document.getElementById('atv-layout-desc');
    const caixa = document.getElementById('atv-layout-campo');
    if (caixa) caixa.hidden = false;
    LAYOUTS.forEach(([v, nome]) => { const o = el('option', null, nome); o.value = v; sel.append(o); });
    let salvo = null;
    try { salvo = localStorage.getItem('aulaviva.atv-layout'); } catch (e) { /* sem armazenamento */ }
    if (salvo && LAYOUTS.some(l => l[0] === salvo)) sel.value = salvo;
    const mostra = () => {
      const l = LAYOUTS.find(x => x[0] === sel.value);
      if (desc && l) desc.textContent = l[2];
    };
    sel.addEventListener('change', () => {
      try { localStorage.setItem('aulaviva.atv-layout', sel.value); } catch (e) { /* sem armazenamento */ }
      mostra();
    });
    mostra();
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', prepararSeletor);
  else prepararSeletor();

  window.imprimirComLayout = imprimirComLayout;
  window.montarFolhaLayout = montarFolha;   // usado pelos testes
  window.LAYOUTS_FOLHA = LAYOUTS.map(l => l[0]);
})();
