/* =====================================================================
   sw.js — Service Worker do Aula Viva
   ---------------------------------------------------------------------
   É um programa que fica entre o site e a rede. Ele guarda cópias dos
   arquivos para o sistema abrir rápido e continuar funcionando quando a
   internet cai — o que acontece muito em escola.

   A estratégia é diferente por tipo de arquivo, e isso é de propósito:

   • ARQUIVOS FIXOS (css, js, ícones): "cache primeiro". São os 500 KB
     de conteúdo que quase nunca mudam. Servir do cache deixa a abertura
     instantânea. Quando eu publicar uma versão nova, o número da VERSAO
     muda e tudo é rebaixado.

   • PÁGINAS E API (php): "rede primeiro". Precisam estar atualizadas,
     porque trazem os dados da conta. Se a rede falhar, aí sim caímos no
     cache — melhor um conteúdo de ontem do que uma tela de erro.

   • NADA de guardar POST: só GET entra no cache. Guardar um POST faria
     o sistema "responder" a um envio sem ele ter acontecido de verdade.
   ===================================================================== */

/* ATENÇÃO — ESTA LINHA TEM DE SUBIR A CADA VERSÃO DO SISTEMA.
   Ela ficou em 'v1' enquanto o sistema foi da 1.3 à 2.0, e o resultado
   foi o pior tipo de defeito: o navegador serviu o app.js ANTIGO junto
   com o index.php NOVO. A mistura quebrou a tela e não havia mensagem
   de erro que apontasse para a causa.

   Agora existe um teste (testar.php) que compara este número com o
   VERSAO do config.php e falha se estiverem diferentes. Esquecer deixou
   de ser possível em silêncio. */
const VERSAO = 'aula-viva-3.36.2';

/* O conteúdo (conteudo.php?arq=...) não é mais arquivo público: sai do
   PHP depois de conferir a sessão. Continua na lista para funcionar sem
   internet, e o endereço aqui tem de ser IDÊNTICO ao do index.php — é a
   chave do cache. Sem sessão, o PHP responde 404, o c.add() falha e o
   item simplesmente não é guardado (veja o install abaixo). Com sessão,
   a cópia fica guardada como a do index.php: é o preço de abrir sem
   internet. */
const FIXOS = [
  './',
  './index.php',
  './inicio.php',
  './manifest.json',
  './assets/css/estilo.css',
  './assets/css/inicio.css',
  './assets/js/inicio.js',
  './assets/css/remover-aula.css',
  './assets/css/agenda.css',
  './assets/js/agenda.js',
  './assets/js/atividades.js',
  './assets/css/atividades.css',
  // layouts ilustrados da folha impressa (atividades-layouts.js): estar na
  // lista também refaz o cache na troca deste arquivo, e o atividades.js
  // novo passa a ser servido no lugar do antigo
  './assets/js/atividades-layouts.js',
  './assets/css/atividades-layouts.css',
  './assets/css/open-props-lite.css',
  './assets/css/ui-moderno.css',
  './assets/css/portal-professor.css',
  './assets/js/tema.js',
  './assets/js/anti-copia.js',
  './assets/js/icones.js',
  './assets/js/disciplinas.js',
  './conteudo.php?arq=dados',
  './conteudo.php?arq=exemplos',
  './conteudo.php?arq=aulas',
  './assets/js/visuais.js',
  './assets/js/calculadora.js',
  './assets/js/matriz-editor.js',
  './assets/js/calculadora-ui.js',
  './assets/js/ui-moderno.js',
  './assets/js/portal-professor.js',
  // ferramentas de IA (3.36.0): a tela abre sem rede, mas os pedidos ao
  // api/ia.php vão sempre à rede (SO_NA_REDE, abaixo)
  './assets/js/ia.js',
  './assets/css/ia.css',
  './conteudo.php?arq=exercicios',
  './conteudo.php?arq=didatica',
  './conteudo.php?arq=ilustracoes',
  './conteudo.php?arq=sistematizacoes',
  // Disciplinas do Ensino Médio: o mesmo endereço do index.php, um por série
  './conteudo.php?arq=fisica-1',
  './conteudo.php?arq=fisica-2',
  './conteudo.php?arq=fisica-3',
  './conteudo.php?arq=quimica-1',
  './conteudo.php?arq=quimica-2',
  './conteudo.php?arq=quimica-3',
  './conteudo.php?arq=portugues-1',
  './conteudo.php?arq=portugues-2',
  './conteudo.php?arq=portugues-3',
  './conteudo.php?arq=biologia-1',
  './conteudo.php?arq=biologia-2',
  './conteudo.php?arq=biologia-3',
  './conteudo.php?arq=historia-1',
  './conteudo.php?arq=historia-2',
  './conteudo.php?arq=historia-3',
  './conteudo.php?arq=filosofia-1',
  './conteudo.php?arq=filosofia-2',
  './conteudo.php?arq=filosofia-3',
  './conteudo.php?arq=sociologia-1',
  './conteudo.php?arq=sociologia-2',
  './conteudo.php?arq=sociologia-3',
  './conteudo.php?arq=portugues-f1',
  './conteudo.php?arq=portugues-f2',
  './conteudo.php?arq=portugues-f3',
  './conteudo.php?arq=portugues-f4',
  './conteudo.php?arq=portugues-f5',
  './conteudo.php?arq=portugues-f6',
  './conteudo.php?arq=portugues-f7',
  './conteudo.php?arq=portugues-f8',
  './conteudo.php?arq=portugues-f9',
  './conteudo.php?arq=historia-f1',
  './conteudo.php?arq=historia-f2',
  './conteudo.php?arq=historia-f3',
  './conteudo.php?arq=historia-f4',
  './conteudo.php?arq=historia-f5',
  './conteudo.php?arq=historia-f6',
  './conteudo.php?arq=historia-f7',
  './conteudo.php?arq=historia-f8',
  './conteudo.php?arq=historia-f9',
  './conteudo.php?arq=ciencias-f1',
  './conteudo.php?arq=ciencias-f2',
  './conteudo.php?arq=ciencias-f3',
  './conteudo.php?arq=ciencias-f4',
  './conteudo.php?arq=ciencias-f5',
  './conteudo.php?arq=ciencias-f6',
  './conteudo.php?arq=ciencias-f7',
  './conteudo.php?arq=ciencias-f8',
  './conteudo.php?arq=ciencias-f9',
  './assets/js/armazem-local.js',
  './assets/js/app.js',
  './assets/icones/icone-192.png',
  './assets/icones/icone-512.png'
];

/* Endereços que o Service Worker não toca (nem guarda, nem serve do cache). */
const NUNCA_GUARDAR = /\/(assinatura\.php|api\/mercadopago\.php)$/;

/* Dados de OUTRAS pessoas (3.25.0): o painel de contas mostra e-mail, IP
   e cidade de todo mundo que está conectado. Nem cópia no cache do
   aparelho do administrador — sem internet a página não serve para nada. */
const SO_NA_REDE = /\/(admin\.php|api\/(horarios|chamada|atividades|atividade-ia|ia)\.php)$/;

/* Sair (3.25.0). Depois do Sair, o cache ainda guardava o index.php (com o
   nome do professor), a conta.php (e-mail e aparelhos), as respostas da
   API e o conteúdo pago — conferido com o navegador de teste. Sem
   internet, o app abria essas cópias e parecia continuar logado. Ao ver
   o sair.php, apagamos toda cópia de página PHP e da raiz; ficam só os
   arquivos fixos (css, js, ícones), que não têm dado de ninguém. */
function esquecerCopiasDaConta(){
  return caches.open(VERSAO).then(c => c.keys().then(pedidos => Promise.all(
    pedidos
      .filter(p => { const u = new URL(p.url); return /\.php$/.test(u.pathname) || u.pathname.endsWith('/'); })
      .map(p => c.delete(p))
  )));
}

self.addEventListener('install', ev => {
  ev.waitUntil(
    caches.open(VERSAO).then(c =>
      // addAll falha inteiro se UM arquivo faltar; por isso pedimos um a
      // um e ignoramos os que falharem. Um ícone ausente não pode
      // impedir a instalação do app.
      // cache: 'reload' (3.28.2): busca NA REDE, sem passar pelo cache HTTP
      // do navegador. Sem isso, o app.js velho que o navegador ainda tinha
      // guardado entrava no cache da versão NOVA, e a tela quebrava na
      // segunda visita depois da atualização.
      Promise.all(FIXOS.map(u => c.add(new Request(u, {cache: 'reload'})).catch(() => null)))
    ).then(() => self.skipWaiting())
  );
});

self.addEventListener('activate', ev => {
  ev.waitUntil(
    caches.keys()
      .then(nomes => Promise.all(
        nomes.filter(n => n !== VERSAO).map(n => caches.delete(n))
      ))
      .then(() => self.clients.claim())
      .then(() => {
        // Avisa as abas abertas que o conteúdo mudou. Sem isso, quem
        // estiver com o sistema aberto continua com os arquivos velhos
        // na memória até fechar e abrir de novo.
        return self.clients.matchAll({type: 'window'}).then(abas => {
          abas.forEach(a => a.postMessage({tipo: 'versao-nova', versao: VERSAO}));
        });
      })
  );
});

self.addEventListener('fetch', ev => {
  const req = ev.request;

  // só mexemos em GET do próprio site
  if (req.method !== 'GET') return;
  if (new URL(req.url).origin !== self.location.origin) return;

  // Pagamento nunca passa pelo cache (3.23.0): a página de assinatura
  // traz o token CSRF, o código Pix de um pedido e a situação da conta,
  // que não podem aparecer velhos; o webhook é do servidor do Mercado
  // Pago. Sem respondWith, o navegador busca direto na rede.
  if (NUNCA_GUARDAR.test(new URL(req.url).pathname)) return;
  if (SO_NA_REDE.test(new URL(req.url).pathname)) return;

  // Sair: o pedido vai direto à rede, e as cópias com dados da conta saem.
  if (/\/sair\.php$/.test(new URL(req.url).pathname)) {
    ev.waitUntil(esquecerCopiasDaConta());
    return;
  }

  const ehPHP = /\.php($|\?)/.test(req.url) || req.mode === 'navigate';

  if (ehPHP){
    // rede primeiro: dados da conta têm de estar atuais
    ev.respondWith(
      fetch(req)
        .then(res => {
          // guarda uma cópia para o caso de a rede cair depois — só de
          // resposta boa: um 404 do conteudo.php (sessão expirada) não
          // pode apagar a cópia boa que serviria sem internet.
          if (res.ok){
            const copia = res.clone();
            caches.open(VERSAO).then(c => c.put(req, copia)).catch(() => {});
          }
          return res;
        })
        .catch(() => caches.match(req).then(r => r || caches.match('./index.php')))
    );
    return;
  }

  // cache primeiro: css, js, imagens.
  // As páginas pedem "app.js?v=3.28.2" (3.28.2): o número no endereço
  // impede que um Service Worker ANTIGO entregue o app.js velho com a
  // página nova. Aqui o "?v=" é ignorado na busca, mas SÓ no cache desta
  // versão: o app.js guardado na instalação (sem "?v=") é o desta mesma
  // versão, e o sistema continua abrindo sem internet.
  ev.respondWith(
    caches.open(VERSAO).then(c => c.match(req, {ignoreSearch: true})).then(achado => {
      if (achado) return achado;
      return fetch(req).then(res => {
        if (res && res.status === 200 && res.type === 'basic'){
          const copia = res.clone();
          caches.open(VERSAO).then(c => c.put(req, copia)).catch(() => {});
        }
        return res;
      });
    })
  );
});
