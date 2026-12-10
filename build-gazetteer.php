<?php

// Read gazetteer CSV files in wikidata/ and build gazetteer.json, the table of names
// and places used by gazetteer.php.
//
// Which names go into the gazetteer:
//   - the English label (always)
//   - the English Wikipedia title, minus any "(disambiguation)" suffix
//   - short forms of those, e.g. "Amazonas Department" => "Amazonas" (admin areas only)
//   - abbreviated forms, e.g. "Udzungwa Mts", "St. Helena" (see abbreviated_names())
//   - for rivers, single-word names only with "River" ("Main River", "River Main")
//   - alternate names, which wikidata/wikidata.php tags with a language, e.g.
//     "pt:Amazonas", "en-alias:State of Amazonas". Only English aliases, Chinese and
//     Japanese labels, and labels in the place's official languages are fetched, so
//     we keep those, but drop alternates that are likely to cause false matches (see
//     keep_alternate_name()). Untagged names (older CSV files) get the same checks.

require_once(dirname(__FILE__) . '/gazetteer.php');

//----------------------------------------------------------------------------------------
// http://stackoverflow.com/a/5996888/9684
function translate_quoted($string) {
  $search  = array("\\t", "\\n", "\\r");
  $replace = array( "\t",  "\n",  "\r");
  return str_replace($search, $replace, $string);
}

//----------------------------------------------------------------------------------------
// Words that on their own don't identify a place
$generic_words = array_flip(array(
	'north', 'south', 'east', 'west', 'northern', 'southern', 'eastern', 'western',
	'northeast', 'northwest', 'southeast', 'southwest', 'north-east', 'north-west',
	'south-east', 'south-west', 'northeastern', 'northwestern', 'southeastern',
	'southwestern', 'central', 'centre', 'center', 'middle', 'upper', 'lower',
	'great', 'greater', 'new', 'old', 'capital', 'federal', 'national', 'district',
	'province', 'region', 'state', 'department', 'county', 'territory', 'area',
	'zone', 'island', 'islands', 'governorate', 'municipality', 'division',
	'river', 'rivers', 'lake', 'lakes', 'mountain', 'mountains', 'coast', 'gulf',
	'bay', 'valley', 'highlands', 'lowlands', 'plateau', 'plains',
	'the', 'of', 'and',
	// abbreviations (see abbreviated_names()), compared without trailing dots
	'mt', 'mts', 'mtns', 'i', 'is', 'isl', 'isls', 'n', 'p', 'np', 'nat', 'park', 
	'prov', 'dist', 'distr', 'dept', 'dep', 'st', 'l', 'r', 'pen', 'penin',
));

//----------------------------------------------------------------------------------------
// Names never to add, see wikidata/stopnames.txt
$stop_names = array();
foreach (@file(dirname(__FILE__) . '/wikidata/stopnames.txt') ?: array() as $line)
{
	$line = trim($line);
	if ($line != '' && $line[0] != '#')
	{
		$stop_names[$line] = true;
	}
}

//----------------------------------------------------------------------------------------
function strip_disambiguation($name)
{
	return trim(preg_replace('/\s*\([^)]*\)\s*$/u', '', $name));
}

//----------------------------------------------------------------------------------------
// Short form of an administrative name, e.g. "Amazonas Department" => "Amazonas",
// "Province of Loja" => "Loja". Text often uses the short form. Returns null if the 
// name doesn't have an admin word to remove.
function short_admin_name($name)
{
	$admin = 'Department|Region|Province|State|Governorate|District|Prefecture|County|'
		. 'Oblast|Krai|Okrug|Republic|Territory|Division|Municipality|Voivodeship|'
		. 'Canton|Parish|Emirate';
	
	if (preg_match('/^(.+?)\s+(' . $admin . ')$/u', $name, $m))
	{
		return $m[1];
	}
	if (preg_match('/^(' . $admin . ')\s+of\s+(?:the\s+)?(.+)$/u', $name, $m))
	{
		return $m[2];
	}
	return null;
}

//----------------------------------------------------------------------------------------
// Abbreviated forms commonly used in specimen data and older literature, e.g.
// "Udzungwa Mountains" => "Udzungwa Mts", "Mts.", "Mtns"; "Saint Helena" => "St. Helena".
// Only whole words are replaced, and every combination is generated (a name with 
// two abbreviable words gets each mix). The forms still have to pass 
// keep_alternate_name(), so a name can't be reduced to only generic words.
$abbreviations = array(
	'Mountains'     => array('Mts', 'Mts.', 'Mtns', 'Mtns.'),
	'Mount'         => array('Mt', 'Mt.'),
	'Islands'       => array('Is.', 'Isl.', 'Isls.'),
	'Island'        => array('I.', 'Is.', 'Isl.'),
	'National Park' => array('N.P.', 'NP', 'Nat. Park'),
	'Province'      => array('Prov.'),
	'District'      => array('Dist.', 'Distr.'),
	'Department'    => array('Dept.', 'Dep.'),
	'Saint'         => array('St', 'St.'),
	'Peninsula'     => array('Pen.', 'Penin.'),
	'River'         => array('R.'),
);

function abbreviated_names($name)
{
	global $abbreviations;
	
	$forms = array($name);
	foreach ($abbreviations as $word => $replacements)
	{
		$pattern = '/(?<![\p{L}\p{M}])' . preg_quote($word, '/') . '(?![\p{L}\p{M}])/u';
		$more = array();
		foreach ($forms as $form)
		{
			if (preg_match($pattern, $form))
			{
				foreach ($replacements as $r)
				{
					$more[] = preg_replace($pattern, $r, $form);
				}
			}
		}
		$forms = array_merge($forms, $more);
	}
	
	array_shift($forms); // the name itself
	return array_values(array_unique($forms));
}

//----------------------------------------------------------------------------------------
// Decide whether an alternate name (not the primary English label) goes into the gazetteer
function keep_alternate_name($name, $lang)
{
	global $generic_words;

	// Names need at least one letter (Wikidata has flag emoji as labels)
	if (!preg_match('/\p{L}/u', $name))
	{
		return false;
	}
	
	// Names in scripts without Latin letters (Chinese, Japanese, Georgian, ...) can't
	// collide with English text, and are useful for text in those languages
	if (!preg_match('/\p{Latin}/u', $name))
	{
		return true;
	}

	// Place names start with a capital letter; lower-case aliases such as "per" would
	// match ordinary words (matching is case-sensitive)
	if (!preg_match('/^\p{Lu}/u', $name))
	{
		return false;
	}

	// Short aliases ("PE", "WA") are mostly codes that collide with other things
	if (mb_strlen($name) < 4)
	{
		return false;
	}

	// Names made only of generic words ("Western", "Central", "Provincia Central" is
	// not caught here but only comes from a Spanish-speaking country's own labels)
	$words = preg_split('/[\s,]+/u', mb_strtolower($name), -1, PREG_SPLIT_NO_EMPTY);
	$all_generic = true;
	foreach ($words as $w)
	{
		if (!isset($generic_words[rtrim($w, '.')]))
		{
			$all_generic = false;
			break;
		}
	}
	if ($all_generic)
	{
		return false;
	}

	return true;
}

//----------------------------------------------------------------------------------------
// Parse "lang:name|lang:name|..." (or untagged "name|name") into a list of names to use
function alternate_names($value)
{
	$names = array();
	foreach (explode('|', $value) as $tagged)
	{
		$tagged = trim($tagged);
		if ($tagged == '')
		{
			continue;
		}

		$lang = '';
		$name = $tagged;
		if (preg_match('/^([a-z]{2,3}(?:-[a-z0-9]+)*):(.+)$/u', $tagged, $m))
		{
			$lang = $m[1];
			$name = $m[2];
		}

		$name = strip_disambiguation($name);

		if ($name != '' && keep_alternate_name($name, $lang))
		{
			$names[] = $name;
		}
	}
	return $names;
}

//----------------------------------------------------------------------------------------

$gazetteer = new Gazetteer();

// map each source file to a feature type, used as a weak prior when resolving names
$file_types = array(
	'countries.csv' => 'country',
	'adm1.csv'      => 'adm1',
	'islands.csv'   => 'island',
	'archipelagos.csv' => 'archipelago',
	'capitals.csv'  => 'capital',
	'mountains.csv' => 'range',
	'rivers.csv'    => 'river',
);

// if the same place turns up in more than one file, keep the "biggest" type
$type_rank = array('country' => 7, 'archipelago' => 6, 'island' => 5, 'adm1' => 4, 
	'range' => 3, 'river' => 3, 'capital' => 2, 'other' => 1);

// Collect records first, keyed by Wikidata id. Some places (e.g., Borneo) belong to
// several countries, so records carry a list of country codes.
$things = array();

$basedir = dirname(__FILE__) . '/wikidata';

$files = scandir($basedir);

$names_kept = 0;
$names_dropped = 0;

foreach ($files as $filename)
{
	if (!preg_match('/\.csv$/', $filename))
	{
		continue;
	}

	echo $filename . "\n";

	$type = isset($file_types[$filename]) ? $file_types[$filename] : 'other';

	$file_handle = fopen($basedir . '/' . $filename, "r") or die("couldn't open $filename");

	$headings = array();
	$row_count = 0;

	while (!feof($file_handle))
	{
		$row = fgetcsv($file_handle, 0, translate_quoted(','), translate_quoted('"'));

		if (!is_array($row) || count($row) < 2)
		{
			continue;
		}

		if ($row_count++ == 0)
		{
			$headings = $row;
			continue;
		}

		$obj = new stdclass;
		foreach ($row as $k => $v)
		{
			if ($v != '')
			{
				switch ($headings[$k])
				{
					// ensure coordinates are treated as numbers in JSON
					case 'longitude':
					case 'latitude':
						$obj->{$headings[$k]} = floatval($v);
						break;

					default:
						$obj->{$headings[$k]} = $v;
						break;
				}
			}
		}

		if (!isset($obj->name))
		{
			continue;
		}

		$obj->type = $type;

		$obj->country_codes = isset($obj->country_code)
			? array_values(array_unique(explode('|', $obj->country_code)))
			: array();
		if (count($obj->country_codes) > 0)
		{
			$obj->country_code = $obj->country_codes[0];
		}

		// the names this record will be found by
		$raw_count = isset($obj->alternate_names) ? count(explode('|', $obj->alternate_names)) : 0;
		$names = array($obj->name);
		if (isset($obj->enwiki_title))
		{
			$names[] = strip_disambiguation($obj->enwiki_title);
		}
		if ($type == 'adm1' || $type == 'other')
		{
			foreach ($names as $n)
			{
				$short = short_admin_name($n);
				if ($short && keep_alternate_name($short, 'en'))
				{
					$names[] = $short;
				}
			}
		}
		if (isset($obj->alternate_names))
		{
			$alternates = alternate_names($obj->alternate_names);
			$names_dropped += $raw_count - count($alternates);
			$names = array_merge($names, $alternates);
		}
		// Rivers: many are named by a single word that is also an ordinary word ("Main",
		// "Inn", "Save", "Green"), so a single-word river name is only used with
		// "River": "Main" => "Main River", "River Main". Longer names ("Congo River",
		// "Rio Negro") and names in non-Latin scripts are kept as they are.
		if ($type == 'river')
		{
			$river_names = array();
			foreach ($names as $n)
			{
				if (preg_match('/\s/u', trim($n)) || !preg_match('/\p{Latin}/u', $n))
				{
					$river_names[] = $n;
				}
				else
				{
					$river_names[] = $n . ' River';
					$river_names[] = 'River ' . $n;
				}
			}
			$names = $river_names;
		}
		
		// abbreviated forms of every name so far
		foreach ($names as $n)
		{
			foreach (abbreviated_names($n) as $abbreviated)
			{
				if (keep_alternate_name($abbreviated, 'en'))
				{
					$names[] = $abbreviated;
				}
			}
		}
		
		$names = array_filter($names, function ($n) use ($stop_names) { return !isset($stop_names[$n]); });
		$obj->names = array_values(array_unique($names));

		$key = isset($obj->wikidata_id) ? $obj->wikidata_id : $filename . $row_count;

		if (isset($things[$key]))
		{
			// merge with an existing record for the same place
			$existing = $things[$key];
			$existing->country_codes = array_values(array_unique(
				array_merge($existing->country_codes, $obj->country_codes)));
			$existing->names = array_values(array_unique(
				array_merge($existing->names, $obj->names)));
			if ($type_rank[$obj->type] > $type_rank[$existing->type])
			{
				$existing->type = $obj->type;
			}
		}
		else
		{
			$things[$key] = $obj;
		}
	}

	fclose($file_handle);
}

// fields kept in each place record (the rest are only needed while building)
$keep_fields = array('wikidata_id', 'name', 'enwiki_title', 'type', 'country_code', 
	'country_codes', 'latitude', 'longitude', 'geonames_id', 'osm_id');

foreach ($things as $key => $thing)
{
	$names_kept += count($thing->names);
	
	$place = new stdclass;
	foreach ($keep_fields as $field)
	{
		if (isset($thing->$field))
		{
			$place->$field = $thing->$field;
		}
	}
	if (!isset($place->wikidata_id))
	{
		$place->wikidata_id = $key;
	}
	
	$gazetteer->add($place, $thing->names);
}

echo count($things) . " places, " . count($gazetteer->names) . " distinct names ($names_kept place-name pairs), $names_dropped alternate names dropped\n";

$gazetteer->save(dirname(__FILE__) . '/gazetteer.json');

?>
