/* Modelos pedagógicos são biblioteca editorial, não respostas de IA. */
const MODELOS_ATIVIDADES = [
 {nome:'Investigação guiada',acao:'Formule uma hipótese, escolha dados que permitam testá-la e compare o resultado com sua previsão.',produto:'Relatório curto com hipótese, procedimento, dados e conclusão.'},
 {nome:'Situação-problema',acao:'Identifique o que se pede, separe dados relevantes, proponha duas estratégias e justifique a escolha de uma delas.',produto:'Resolução comentada com verificação e interpretação do resultado.'},
 {nome:'Estações de aprendizagem',acao:'Organize três estações: representação visual, resolução e explicação. Registre uma descoberta e uma dúvida em cada estação.',produto:'Ficha das três estações e síntese individual.'},
 {nome:'Análise de erros',acao:'Produza uma solução correta e outra com um erro de raciocínio. Peça à dupla para localizar o erro, explicar sua causa e corrigir.',produto:'Quadro com erro, justificativa e correção.'},
 {nome:'Projeto aplicado',acao:'Escolha um problema da escola, defina uma pergunta investigável, planeje a coleta de dados e construa uma proposta apoiada nos resultados.',produto:'Proposta com dados, representação, limites e decisão justificada.'},
 {nome:'Debate com evidências',acao:'Compare duas explicações para a mesma situação. Separe afirmações de evidências e defenda sua conclusão respeitando os argumentos da outra equipe.',produto:'Texto argumentativo com evidências e revisão da conclusão.'},
 {nome:'Oficina de representações',acao:'Represente o conceito por texto, esquema e exemplo. Explique o que cada representação evidencia e onde deixa de ser útil.',produto:'Painel com três representações conectadas.'},
 {nome:'Desafio cooperativo',acao:'Distribua os papéis de leitor, estrategista, verificador e relator. Resolva o desafio em equipe e depois explique individualmente a estratégia.',produto:'Registro coletivo e saída individual com autoavaliação.'}
];
function montarMaterial(item, tipo, modelo, quantidade, semente){
 const m=MODELOS_ATIVIDADES[modelo] || MODELOS_ATIVIDADES[0];
 const geradas=gerarExercicios(item,quantidade,semente);
 const fixas=typeof praticaFixa==='function'?praticaFixa(item.cod,quantidade):[];
 const base=geradas.length?geradas:fixas;
 const comandos=[
  'Explique com suas palavras o conceito de {tema} e apresente um exemplo. Identifique os elementos que tornam seu exemplo adequado.',
  'Represente uma situação de {tema} por um esquema, tabela ou desenho. Explique cada elemento e sua relação com o conceito.',
  'Crie e resolva um problema sobre {tema}. Declare todos os dados, mostre os passos e confira se a resposta atende ao que foi pedido.',
  'Compare duas estratégias para estudar {tema}. Aplique ambas ao mesmo exemplo e justifique em qual situação escolheria cada uma.',
  'Analise um erro comum em {tema}: escreva uma tentativa incorreta, localize o passo problemático e apresente a correção justificada.',
  'Relacione {tema} a uma situação do cotidiano. Declare suas suposições, descreva como obteria dados e discuta os limites da conclusão.',
  'Elabore uma pergunta de investigação sobre {tema}. Apresente uma previsão, um procedimento seguro com materiais acessíveis e como registraria os resultados.',
  'Construa uma síntese de {tema} conectando conceito, exemplo e aplicação. Explique como verificaria a coerência dessas conexões.'
 ];
 const n=Math.max(1,Math.min(20,quantidade));
 const qs=base.map(q=>({enunciado:String(q.enunciado),resposta:String(q.resposta),pontos:0}));
 // Perguntas abertas complementam os exercícios disponíveis, sem repetir para atingir uma cota.
 for(let i=0;qs.length<n&&i<comandos.length;i++) qs.push({enunciado:comandos[i].replaceAll('{tema}',item.titulo),resposta:'Critérios para revisar: correção conceitual em '+item.titulo+'; exemplo coerente; explicação do raciocínio; verificação ou discussão dos limites. Aceitar estratégias equivalentes justificadas.',pontos:0});
 qs.splice(n);
 qs.forEach((q,i)=>q.pontos=(Math.floor(1000/qs.length)+(i<1000%qs.length?1:0))/100);
 const sis=typeof sistematizacaoDe==='function'?sistematizacaoDe(item):null;
 const textoSis=sis&&sis.sintese?'Retome a síntese ('+sis.sintese+') e corrija equívocos com evidências.':'retome o conceito e corrija equívocos com evidências.';
 return {tipo,titulo:(tipo==='prova'?'Prova — ':'Atividade — ')+item.titulo,turma:'',tema:item.titulo,serie:item.serie,
 objetivos:item.texto+'\nExplicar o raciocínio, comparar estratégias e verificar a coerência das respostas.',
 instrucoes:tipo==='prova'?'Leia todas as questões. Registre o raciocínio e as unidades quando necessário. Revise suas respostas. Tempo sugerido: 50 minutos. Materiais permitidos: definidos pelo professor.':'Trabalhe com atenção às evidências. Registre suas tentativas, justifique as escolhas e revise após a discussão com a turma.',
 etapas:'Modelo: '+m.nome+'\nRecursos: caderno, lápis, quadro e materiais de representação acessíveis.\n1. Diagnóstico (5 min): peça um exemplo de '+item.titulo+' e registre as ideias iniciais.\n2. Problematização (5 min): apresente uma situação relacionada ao objetivo e recolha previsões.\n3. Desenvolvimento (20 min): '+m.acao+'\n4. Socialização (10 min): compare produções e discuta estratégias diferentes.\n5. Sistematização (5 min): '+textoSis+'\n6. Avaliação de saída (5 min): peça uma explicação individual e uma dúvida.\nProduto esperado: '+m.produto,
 criterios:'Correção conceitual (40%): inicial — apresenta equívocos; em desenvolvimento — acerta com apoio; consolidado — aplica e explica.\nEstratégia e evidências (40%): inicial — não justifica; em desenvolvimento — justifica parcialmente; consolidado — apresenta etapas e verifica.\nComunicação (20%): inicial — registro incompleto; em desenvolvimento — registro compreensível; consolidado — linguagem clara e representações adequadas.',
 adaptacoes:'Apoio: dividir as tarefas em passos, oferecer leitura compartilhada e exemplos visuais. Permitir resposta oral ou por esquema com os mesmos objetivos.\nAprofundamento: variar um dado ou uma condição e pedir uma previsão justificada.\nRetomada: agrupar dúvidas da avaliação de saída e propor nova situação com apoio.',questoes:qs};
}
(()=>{
 const $=id=>document.getElementById(id); if(!$('t-atv'))return;
 let material=null,id=0,versao=0,sujo=false,ocupado=false,iaConfigurada=false;
 const campos=['titulo','turma','objetivos','instrucoes','etapas','criterios','adaptacoes'];
 const local=typeof modoLocal==='function'&&modoLocal();
 const aviso=t=>$('atv-aviso').textContent=t;
 const node=(tag,text)=>{const e=document.createElement(tag);e.textContent=text;return e;};
 const botao=(t,f)=>{const b=node('button',t);b.type='button';b.className='botao mini';b.onclick=f;return b;};
 async function api(endpoint,body){const r=await fetch('api/'+endpoint.split('?')[0]+'.php'+(endpoint.includes('?')?'?'+endpoint.split('?')[1]:''),{method:body?'POST':'GET',headers:body?{'Content-Type':'application/json','X-CSRF':CSRF}:{},body:body?JSON.stringify(body):undefined});return apiJson(r);}
 function bloquear(v){ocupado=v;$('atv-campos').disabled=v;$('atv-montar').disabled=v;$('atv-salvos').querySelectorAll('button').forEach(b=>b.disabled=v);}
 function podeTrocar(){return !ocupado&&(!sujo||confirm('Descartar as alterações ainda não salvas?'));}
 function capturar(){campos.forEach(k=>material[k]=$('atv-'+k).value);return material;}
 function total(){$('atv-total').textContent='· '+material.questoes.reduce((a,q)=>a+Number(q.pontos||0),0).toFixed(2)+' pontos';}
 function pintarQuestoes(){const box=$('atv-questoes');box.replaceChildren();material.questoes.forEach((q,i)=>{
  const a=node('article','');a.className='atv-questao';a.append(node('h3','Questão '+(i+1)));
  for(const [k,n] of [['enunciado','Enunciado'],['resposta','Gabarito / critérios esperados'],['pontos','Pontos']]){
   const l=node('label',n);l.className='campo';const input=document.createElement(k==='pontos'?'input':'textarea');
   if(k==='pontos'){input.type='number';input.min=0;input.max=100;input.step='0.01';}else{input.rows=3;input.maxLength=4000;}
   input.required=true;input.value=q[k];input.oninput=()=>{q[k]=k==='pontos'?Number(input.value):input.value;sujo=true;total();};l.append(input);a.append(l);
  }
  a.append(botao('Subir questão',()=>{if(i){[material.questoes[i-1],material.questoes[i]]=[q,material.questoes[i-1]];sujo=true;pintarQuestoes();}}),botao('Remover questão',()=>{if(material.questoes.length===1){aviso('Mantenha ao menos uma questão.');return;}if(confirm('Remover esta questão?')){material.questoes.splice(i,1);sujo=true;pintarQuestoes();}}));box.append(a);
 });total();}
 function pintar(){campos.forEach(k=>$('atv-'+k).value=material[k]||'');$('atv-editor').hidden=false;pintarQuestoes();}
 function nomeDisc(x){return typeof disciplinaDe==='function'?disciplinaDe(x).nome:(x.disciplina||'Matemática');}
 // Busca sem acento ("historia" acha História) e opções agrupadas por disciplina:
 // são 600+ assuntos, e um <select> plano obrigava a percorrer todos no teclado.
 function chaveBusca(t){t=String(t||'');return typeof semAcento==='function'?semAcento(t):t.normalize('NFD').replace(/[̀-ͯ]/g,'').toLowerCase();}
 function temas(){const termo=$('atv-busca').value.trim(),busca=chaveBusca(termo),sel=$('atv-tema'),grupos=new Map();sel.replaceChildren();
  ITENS.filter(x=>chaveBusca(x.titulo+' '+x.serie+' '+(x.eixo||'')+' '+nomeDisc(x)+' '+x.cod).includes(busca)).forEach(x=>{const n=nomeDisc(x);if(!grupos.has(n)){const g=document.createElement('optgroup');g.label=n;grupos.set(n,g);sel.append(g);}const o=node('option',x.titulo+' · '+x.serie);o.value=x.cod;grupos.get(n).append(o);});
  if(termo){const n=sel.options.length;aviso(n?n+(n===1?' conteúdo encontrado':' conteúdos encontrados')+' para "'+termo+'".':'Nenhum conteúdo para "'+termo+'". Tente outra palavra ou o nome da disciplina.');}}
 MODELOS_ATIVIDADES.forEach((m,i)=>{const o=node('option',m.nome);o.value=i;$('atv-modelo').append(o);});
 $('atv-busca').oninput=temas;temas();
 $('atv-montar').onclick=()=>{if(!podeTrocar())return;const item=ITENS.find(x=>x.cod===$('atv-tema').value);if(!item){aviso('Escolha um conteúdo.');return;}const n=Number($('atv-quantidade').value);if(!Number.isInteger(n)||n<1||n>20){aviso('Escolha de 1 a 20 questões.');return;}
 material=montarMaterial(item,$('atv-tipo').value,Number($('atv-modelo').value),n,Date.now());material.turma=estado.turma.nome||'';id=versao=0;sujo=true;pintar();aviso(material.questoes.length+' questões montadas. Revise o planejamento, as questões e o gabarito. A biblioteca pode oferecer menos questões que o solicitado.');};
 $('atv-acrescentar').onclick=()=>{
 if(ocupado)return;if(!material){aviso('Monte ou abra um material primeiro.');return;}
 const item=ITENS.find(x=>x.cod===$('atv-tema').value);const n=Number($('atv-quantidade').value);
 if(!item||!Number.isInteger(n)||n<1||n>20){aviso('Selecione um conteúdo e de 1 a 20 questões.');return;}
 const novas=montarMaterial(item,material.tipo,0,n,Date.now()).questoes;
 if(material.questoes.length+novas.length>30){aviso('O material aceita até 30 questões. Reduza a quantidade.');return;}
 material.questoes.push(...novas);sujo=true;pintarQuestoes();aviso('Questões acrescentadas. Revise os objetivos e a pontuação total do material.');
 };
 campos.forEach(k=>$('atv-'+k).oninput=()=>sujo=true);
 $('atv-adicionar').onclick=()=>{if(material.questoes.length>=30){aviso('Limite de 30 questões.');return;}material.questoes.push({enunciado:'',resposta:'',pontos:1});sujo=true;pintarQuestoes();};
 async function listar(){if(local){$('atv-salvos').textContent='Salvar na conta requer a versão com servidor.';return;}try{const d=await api('atividades');$('atv-salvos').replaceChildren();for(const r of d.materiais){$('atv-salvos').append(botao(r.titulo+' · '+r.tipo,async()=>{if(!podeTrocar())return;bloquear(true);try{const d=await api('atividades?id='+r.id);material=d.dados;id=Number(d.id);versao=Number(d.versao);sujo=false;pintar();aviso('Material carregado.');}catch(e){aviso(e.message);}finally{bloquear(false);}}),botao('Remover '+r.titulo,async()=>{if(ocupado||!confirm('Remover este material salvo?'))return;bloquear(true);try{await api('atividades',{acao:'apagar',id:Number(r.id),versao:Number(r.versao)});if(id===Number(r.id)){id=versao=0;sujo=true;}await listar();aviso('Material removido da conta.');}catch(e){aviso(e.message);}finally{bloquear(false);}}));}}catch(e){aviso(e.message);}}
 $('atv-listar').onclick=listar;
 $('atv-editor').onsubmit=async e=>{e.preventDefault();if(ocupado)return;if(local){aviso('Salvar na conta requer servidor. Você pode imprimir seu material.');return;}bloquear(true);try{const d=await api('atividades',{acao:'salvar',id,versao,dados:capturar()});id=d.id;versao=d.versao;sujo=false;aviso('Material salvo na sua conta.');await listar();}catch(e){aviso(e.message+' Seu rascunho foi mantido.');}finally{bloquear(false);}};
 function imprimir(professor){if(!$('atv-editor').reportValidity())return;capturar();
 // Layouts ilustrados (atividades-layouts.js). Sem ele, segue o formato simples abaixo.
 if(typeof imprimirComLayout==='function'&&imprimirComLayout(material,professor))return;
const folha=$('folha');folha.replaceChildren();const area=node('div','');area.className='atv-impressao';area.append(node('h1',material.titulo),node('p','Turma: '+material.turma+'     Nome: ____________________     Data: ____/____/______'),node('p','Valor total: '+material.questoes.reduce((s,q)=>s+q.pontos,0).toFixed(2)),node('p',material.instrucoes));
 if(professor){area.append(node('h2','Versão do professor — gabarito e planejamento'));for(const k of ['objetivos','etapas','criterios','adaptacoes'])area.append(node('p',material[k]));}
 material.questoes.forEach((q,i)=>{const a=node('article','');a.append(node('h2',(i+1)+'. ('+q.pontos+' pontos)'),node('p',q.enunciado));if(professor)a.append(node('p','Resposta / critérios: '+q.resposta));else{const esp=node('div','');esp.className='atv-espaco';a.append(esp);}area.append(a);});folha.append(area);folha.hidden=false;document.body.classList.add('imprimindo-folha');window.print();document.body.classList.remove('imprimindo-folha');folha.hidden=true;}
 $('atv-aluno').onclick=()=>imprimir(false);$('atv-professor').onclick=()=>imprimir(true);
 $('atv-ia').onclick=async()=>{if(ocupado||!iaConfigurada)return;if(!confirm('Substituir o planejamento por uma sugestão da IA? As questões serão mantidas. Revise a sugestão antes de usar.'))return;capturar();bloquear(true);aviso('A IA está desenvolvendo o planejamento…');try{const d=await api('atividade-ia',{tema:material.tema,serie:material.serie});Object.assign(material,d.plano);sujo=true;pintar();aviso('Sugestão da IA aplicada. Revise adequação à turma, tempos e critérios.');}catch(e){aviso(e.message);}finally{bloquear(false);}};
 async function inicializar(){listar();const souCeo=typeof CONTA_CEO!=='undefined'&&CONTA_CEO===true;if(local||!souCeo){if($('atv-ia'))$('atv-ia').remove();if($('atv-ia-estado'))$('atv-ia-estado').remove();return;}$('atv-ia').hidden=false;$('atv-ia-estado').hidden=false;$('atv-ia-estado').textContent='Verificando configuração da IA (exclusivo CEO)…';try{const d=await api('atividade-ia');if(!d.ceo){$('atv-ia').remove();$('atv-ia-estado').remove();return;}iaConfigurada=d.configurada;$('atv-ia').disabled=!iaConfigurada;$('atv-ia-estado').textContent=iaConfigurada?'Modelo configurado (somente CEO): '+d.modelo+'.':'IA desligada (oculta para professores). Cole a chave em Contas → IA do Gemini se quiser testar.';}catch(e){$('atv-ia-estado').textContent='Não foi possível verificar a IA.';}}
 let iniciou=false;new MutationObserver(()=>{if(!$('t-atv').hidden&&!iniciou){iniciou=true;inicializar();}}).observe($('t-atv'),{attributes:true,attributeFilter:['hidden']});
 window.addEventListener('beforeunload',e=>{if(sujo){e.preventDefault();e.returnValue='';}});
})();
