<?php

// Resolve ambiguous place names using "lineage" consensus.
//
// Each hit from Trie::flash() has a list of candidate places sharing that name. Each
// candidate has a lineage (continent > country). The other names found in the same
// text "vote" for the countries and continents they belong to, and for each hit we
// pick the candidate whose lineage gets the most support from the rest of the text.
//
// Votes are counted per distinct name, not per mention, so repeating a name doesn't
// let it outvote everything else. An ambiguous name spreads its vote across its
// candidates, e.g. "Amazonas" (BR, VE, CO, PE) gives 1/4 to each country but a full
// vote to South America.
//
// Three further sources of evidence:
//   - proximity: other names nearby on the map add support that decays with distance,
//     which helps across continental boundaries (e.g., Sulawesi and New Guinea)
//   - explicit parent: "Amazonas, Colombia" or "Sabah (Malaysia)" strongly favours
//     the candidate in that country
//   - a prior favouring matches on a place's primary English name, plus a tiny
//     tie-breaker preferring bigger units
//
// We don't drop anything here: hits get a score and flags so the caller can decide.

require_once(dirname(__FILE__) . '/continents.php');

define('LINEAGE_WEIGHT_COUNTRY',   3.0);
define('LINEAGE_WEIGHT_CONTINENT', 1.0);
define('LINEAGE_WEIGHT_PROXIMITY', 1.0);
define('LINEAGE_WEIGHT_PARENT',   10.0);
define('LINEAGE_WEIGHT_PRIMARY_NAME', 1.0);

// distance (km) at which proximity support falls to 1/e
define('LINEAGE_PROXIMITY_SCALE', 2000.0);

// below this much support from the rest of the text a place is flagged "isolated"
define('LINEAGE_ISOLATED_THRESHOLD', 0.1);

//----------------------------------------------------------------------------------------
// Lineage paths for a candidate: one path per country it belongs to, each path being
// array('continent' => ..., 'country' => ...)
function lineage_paths($thing)
{
	global $country_continent;

	$codes = array();
	if (!empty($thing->country_codes))
	{
		$codes = $thing->country_codes;
	}
	elseif (isset($thing->country_code))
	{
		$codes = array($thing->country_code);
	}

	$paths = array();
	foreach ($codes as $cc)
	{
		$paths[] = array(
			'continent' => isset($country_continent[$cc]) ? $country_continent[$cc] : null,
			'country'   => $cc,
		);
	}
	return $paths;
}

//----------------------------------------------------------------------------------------
// Set of ancestors ("country:BR", "continent:SA") for a candidate
function lineage_ancestors($thing)
{
	$ancestors = array();
	foreach (lineage_paths($thing) as $path)
	{
		$ancestors['country:' . $path['country']] = true;
		if ($path['continent'])
		{
			$ancestors['continent:' . $path['continent']] = true;
		}
	}
	return array_keys($ancestors);
}

//----------------------------------------------------------------------------------------
// Votes cast by one name, given its candidates and their weights (summing to 1): each
// ancestor gets the total weight of the candidates that have it. Also returns the
// candidates' locations, for proximity.
function lineage_votes($weighted)
{
	$votes = array('ancestors' => array(), 'points' => array());
	foreach ($weighted as $item)
	{
		list($thing, $w) = $item;
		foreach (lineage_ancestors($thing) as $a)
		{
			if (!isset($votes['ancestors'][$a]))
			{
				$votes['ancestors'][$a] = 0;
			}
			$votes['ancestors'][$a] += $w;
		}
		if (isset($thing->latitude) && isset($thing->longitude))
		{
			$votes['points'][] = array($thing->latitude, $thing->longitude, $w);
		}
	}
	return $votes;
}

//----------------------------------------------------------------------------------------
function equal_weights($candidates)
{
	$weighted = array();
	$n = count($candidates);
	foreach ($candidates as $thing)
	{
		$weighted[] = array($thing, 1.0 / $n);
	}
	return $weighted;
}

//----------------------------------------------------------------------------------------
// Great circle distance in km
function lineage_distance($lat1, $lon1, $lat2, $lon2)
{
	$r = 6371.0;
	$dlat = deg2rad($lat2 - $lat1);
	$dlon = deg2rad($lon2 - $lon1);
	$a = sin($dlat / 2) * sin($dlat / 2)
		+ cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dlon / 2) * sin($dlon / 2);
	return 2 * $r * asin(min(1.0, sqrt($a)));
}

//----------------------------------------------------------------------------------------
// Support for a candidate from the ancestor votes of the other names. For places in
// several countries take the best-supported path rather than summing, so Borneo isn't
// favoured just for spanning three countries.
function lineage_support($thing, $support)
{
	$best = 0.0;
	foreach (lineage_paths($thing) as $path)
	{
		$s = 0.0;
		$k = 'country:' . $path['country'];
		if (isset($support[$k]))
		{
			$s += LINEAGE_WEIGHT_COUNTRY * $support[$k];
		}
		if ($path['continent'])
		{
			$k = 'continent:' . $path['continent'];
			if (isset($support[$k]))
			{
				$s += LINEAGE_WEIGHT_CONTINENT * $support[$k];
			}
		}
		$best = max($best, $s);
	}
	return $best;
}

//----------------------------------------------------------------------------------------
// Support for a candidate from the locations of the other names
function proximity_support($thing, $points)
{
	if (!isset($thing->latitude) || !isset($thing->longitude))
	{
		return 0.0;
	}
	$s = 0.0;
	foreach ($points as $p)
	{
		$d = lineage_distance($thing->latitude, $thing->longitude, $p[0], $p[1]);
		$s += $p[2] * exp(-$d / LINEAGE_PROXIMITY_SCALE);
	}
	return LINEAGE_WEIGHT_PROXIMITY * $s;
}

//----------------------------------------------------------------------------------------
// Prior, independent of context:
//   - a bonus when the text matches the candidate's primary English name rather than
//     an alias or short form ("Samoa" is Samoa's name but only an alias of American
//     Samoa). About the size of one continent vote, so context can still override it.
//   - a tiny tie-breaker preferring bigger units
function lineage_prior($thing, $text)
{
	$type_rank = array('country' => 6, 'archipelago' => 5, 'island' => 4, 'adm1' => 3, 'range' => 2, 'river' => 2, 'capital' => 1);

	$prior = 0.0;
	if (isset($thing->type) && isset($type_rank[$thing->type]))
	{
		$prior += 0.001 * $type_rank[$thing->type];
	}
	if ((isset($thing->name) && $thing->name == $text)
		|| (isset($thing->enwiki_title) && $thing->enwiki_title == $text))
	{
		$prior += LINEAGE_WEIGHT_PRIMARY_NAME;
	}
	return $prior;
}

//----------------------------------------------------------------------------------------
// Names that are immediately followed by a parent name, as in "Amazonas, Colombia" or
// "Sabah (Malaysia)". Returns text => list of country codes named as parents.
function explicit_parents($hits, $text)
{
	$parents = array();
	if ($text === null)
	{
		return $parents;
	}

	$n = count($hits);
	for ($i = 0; $i + 1 < $n; $i++)
	{
		$a = $hits[$i];
		$b = $hits[$i + 1];
		if (!isset($a->offsets) || !isset($b->offsets))
		{
			continue;
		}
		$between = mb_substr($text, $a->offsets[1], $b->offsets[0] - $a->offsets[1]);
		if (!preg_match('/^\s*[,(]\s*$/u', $between))
		{
			continue;
		}
		foreach ($b->candidates as $parent)
		{
			if (isset($parent->type) && $parent->type == 'country' && !empty($parent->country_codes))
			{
				foreach ($parent->country_codes as $cc)
				{
					$parents[$a->text][$cc] = true;
				}
			}
		}
	}
	return $parents;
}

//----------------------------------------------------------------------------------------
function in_named_parent($thing, $parent_codes)
{
	foreach (lineage_paths($thing) as $path)
	{
		if (isset($parent_codes[$path['country']]))
		{
			return true;
		}
	}
	return false;
}

//----------------------------------------------------------------------------------------
// Resolve hits in place: sets $hit->thing to the chosen candidate and adds
// $hit->resolution with score and flags. Pass the original text to enable the
// "X, Country" rule. Two passes: the first uses soft votes from all candidates, the
// second uses votes from the candidates chosen in the first pass.
function resolve_hits($hits, $text = null)
{
	// group hits by name, since all mentions of the same name get the same answer
	$names = array();
	foreach ($hits as $hit)
	{
		if (!isset($hit->candidates) && isset($hit->thing))
		{
			// old-style hit with a single thing (trie built before candidate lists)
			$hit->candidates = is_array($hit->thing) ? array_values($hit->thing) : array($hit->thing);
		}
		$names[$hit->text] = $hit->candidates;
	}

	$parents = explicit_parents($hits, $text);

	// pass 1: soft votes from every candidate
	$votes = array();
	foreach ($names as $name => $candidates)
	{
		$votes[$name] = lineage_votes(equal_weights($candidates));
	}

	$choice = array();
	for ($pass = 1; $pass <= 2; $pass++)
	{
		$choice = array();
		foreach ($names as $name => $candidates)
		{
			// evidence from every other name
			$support = array();
			$points = array();
			foreach ($votes as $other => $v)
			{
				if ($other == $name)
				{
					continue;
				}
				foreach ($v['ancestors'] as $a => $w)
				{
					$support[$a] = (isset($support[$a]) ? $support[$a] : 0) + $w;
				}
				$points = array_merge($points, $v['points']);
			}

			$best = null;
			$scored = array();
			foreach ($candidates as $thing)
			{
				$lineage = lineage_support($thing, $support);
				$proximity = proximity_support($thing, $points);
				$parent = (isset($parents[$name]) && in_named_parent($thing, $parents[$name]))
					? LINEAGE_WEIGHT_PARENT : 0.0;

				$evidence = $lineage + $proximity + $parent;
				$score = $evidence + lineage_prior($thing, $name);

				$scored[] = array(
					'thing'     => $thing,
					'score'     => $score,
					'evidence'  => $evidence,
					'parent'    => $parent > 0,
				);
				if (!$best || $score > $best['score'])
				{
					$best = end($scored);
				}
			}
			$best['all'] = $scored;
			$choice[$name] = $best;
		}

		// pass 2: hard votes from the pass-1 choices
		$votes = array();
		foreach ($choice as $name => $c)
		{
			$votes[$name] = lineage_votes(array(array($c['thing'], 1.0)));
		}
	}

	$other_names = count($names) - 1;

	foreach ($hits as $hit)
	{
		$c = $choice[$hit->text];
		$hit->thing = $c['thing'];

		$r = new stdclass;
		$r->candidates = count($hit->candidates);
		$r->score = round($c['evidence'], 3);
		$r->explicit_parent = $c['parent'];

		// isolated: almost no support from the rest of the text, even though there are
		// at least two other names to compare against. A hint that this may be a false
		// positive (e.g., a person's name), not a decision.
		$r->isolated = ($other_names >= 2 && $c['evidence'] < LINEAGE_ISOLATED_THRESHOLD);

		// tied: another candidate had as much evidence, so the choice was made by the
		// weak prior (or arbitrarily), not by context
		$r->tied = false;
		foreach ($c['all'] as $s)
		{
			if ($s['thing'] !== $c['thing'] && $s['evidence'] >= $c['evidence'] - 1e-9)
			{
				$r->tied = true;
			}
		}

		if ($r->candidates > 1)
		{
			$r->alternatives = array();
			foreach ($c['all'] as $s)
			{
				if ($s['thing'] !== $c['thing'])
				{
					$alt = new stdclass;
					$alt->name = $s['thing']->name;
					$alt->wikidata_id = isset($s['thing']->wikidata_id) ? $s['thing']->wikidata_id : null;
					$alt->country_codes = isset($s['thing']->country_codes) ? $s['thing']->country_codes : array();
					$alt->score = round($s['evidence'], 3);
					$r->alternatives[] = $alt;
				}
			}
		}

		$hit->resolution = $r;
	}

	return $hits;
}

?>
