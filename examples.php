<?php
// Run a set of example sentences through the parser and resolver: php examples.php
require_once(dirname(__FILE__) . '/gazetteer.php');
require_once(dirname(__FILE__) . '/resolve.php');
$gazetteer = Gazetteer::load(dirname(__FILE__) . '/gazetteer.json');
$texts = [
 "New species of frogs from Amazonas and Pará, Brazil.",
 "A new Begonia from the Western Province of Papua New Guinea and from Sulawesi.",
 "Specimens were collected in Amazonas, Colombia, near the border with Peru.",
 "Records from Amazonas, Venezuela, and Bolívar.",
 "Two new species from Niger State, Nigeria, and from Niger.",
 "A revision of the genus in Borneo, Sabah, and Sarawak.",
 "Western Provinces of the island",
 "Collected in Amazonas.",
 "Material from Chile, Argentina, Bolivia and Chad.",
 "Specimens from Amazonas, Colombia (Leticia) and Loreto, Peru.",
 "Victoria and New South Wales, with records from Tasmania and Queensland.",
];
foreach ($texts as $t) { echo "== $t\n"; foreach (resolve_hits($gazetteer->flash($t), $t) as $h) { $th=$h->thing; $r=$h->resolution;
  echo "  [{$h->text}] -> {$th->name} (".join('/',$th->country_codes).") n={$r->candidates} score={$r->score}".($r->isolated?' ISOLATED':'');
  if (!empty($r->alternatives)) { echo "  alts: "; foreach ($r->alternatives as $a) echo $a->name.'('.join('/',$a->country_codes).')='.$a->score.' '; }
  echo "\n"; } }
