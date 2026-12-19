<?php
/**
 * Campos de período (mês, trimestre, ano ou intervalo) para formulários de filtro com data-autosubmit.
 * @var array<string,mixed> $per  (Http\Controladoria\Filtros::periodo)
 */
use Erp\Http\Controladoria\Filtros;

$anoAtual = (int) date('Y');
$anos = [];
for ($a = $anoAtual + 1; $a >= $anoAtual - 4; $a--) {
    $anos[(string) $a] = (string) $a;
}
$tris = [];
foreach (array_keys($anos) as $a) {
    for ($q = 4; $q >= 1; $q--) {
        $tris[$a . '-' . $q] = $q . 'º tri/' . $a;
    }
}
?>
<div>
  <label class="label" for="f-periodo">Período</label>
  <select class="select" id="f-periodo" name="periodo"><?= options(Filtros::PERIODOS, $per['tipo']) ?></select>
</div>
<div data-show-if="periodo=mes">
  <label class="label" for="f-mes">Mês</label>
  <input type="month" class="input" id="f-mes" name="mes" value="<?= e($per['mes']) ?>">
</div>
<div data-show-if="periodo=trimestre">
  <label class="label" for="f-tri">Trimestre</label>
  <select class="select" id="f-tri" name="tri"><?= options($tris, $per['tri']) ?></select>
</div>
<div data-show-if="periodo=ano">
  <label class="label" for="f-ano">Ano</label>
  <select class="select" id="f-ano" name="ano"><?= options($anos, $per['ano']) ?></select>
</div>
<div data-show-if="periodo=intervalo">
  <label class="label" for="f-de">De</label>
  <input type="date" class="input" id="f-de" name="de" value="<?= e($per['de']) ?>">
</div>
<div data-show-if="periodo=intervalo">
  <label class="label" for="f-ate">Até</label>
  <input type="date" class="input" id="f-ate" name="ate" value="<?= e($per['ate']) ?>">
</div>
