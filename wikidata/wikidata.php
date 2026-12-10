<?php

// Build gazetteer CSV files from Wikidata.
//
// Two stages for each dataset:
//   1. get a list of Wikidata ids (from a SPARQL query, or from a text file of ids)
//   2. fetch details for those ids in small chunks (avoids query timeouts)
//
// Alternate names are tagged with their language, e.g. "pt:Amazonas", so that
// wikidata-to-trie.php can decide which names to use. We fetch:
//   - English aliases                       (tagged "en-alias:")
//   - Chinese and Japanese labels           (tagged "zh:", "ja:")
//   - labels in the official language(s) of the place or of its country
//
// Usage: php wikidata.php [dataset ...]   (default: all datasets)

error_reporting(E_ALL);

mb_internal_encoding("UTF-8");

define('SPARQL_ENDPOINT', 'https://query.wikidata.org/sparql');
define('USER_AGENT', 'gazetteer-builder/0.1 (php-curl)');
define('CHUNK_SIZE', 40);

//----------------------------------------------------------------------------------------
// Run a SPARQL query, return array of rows (each an associative array of strings)
function sparql($query, $tries = 3)
{
	for ($i = 0; $i < $tries; $i++)
	{
		$ch = curl_init();
		curl_setopt_array($ch, array(
			CURLOPT_URL            => SPARQL_ENDPOINT,
			CURLOPT_POST           => true,
			CURLOPT_POSTFIELDS     => http_build_query(array('query' => $query)),
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_TIMEOUT        => 120,
			CURLOPT_HTTPHEADER     => array(
				'Accept: application/sparql-results+json',
				'User-Agent: ' . USER_AGENT,
			),
		));
		$response = curl_exec($ch);
		$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		curl_close($ch);

		if ($code == 200)
		{
			$json = json_decode($response);
			if ($json)
			{
				$rows = array();
				foreach ($json->results->bindings as $binding)
				{
					$row = array();
					foreach ($binding as $k => $v)
					{
						$row[$k] = $v->value;
					}
					$rows[] = $row;
				}
				return $rows;
			}
		}

		// back off and retry (rate limit, timeout, etc.)
		fwrite(STDERR, "  -- HTTP $code, retrying...\n");
		sleep(5 * ($i + 1));
	}

	fwrite(STDERR, "  -- query failed\n");
	return null;
}

//----------------------------------------------------------------------------------------
function qid($uri)
{
	return preg_replace('/^http:\/\/www\.wikidata\.org\/entity\//', '', $uri);
}

//----------------------------------------------------------------------------------------
// Details for a set of ids. Country codes come from the item itself (countries) or
// from its country (P17), plus any territory it lies within (P131); for places in several countries (e.g., Borneo) we get them
// all, separated by "|".
function details_query($ids)
{
	$values = 'wd:' . join(' wd:', $ids);

	return 'SELECT ?wikidata_id ?name ?enwiki_title
  (GROUP_CONCAT(DISTINCT ?tagged; SEPARATOR="|") AS ?alternate_names)
  (GROUP_CONCAT(DISTINCT ?cc; SEPARATOR="|") AS ?country_code)
  (GROUP_CONCAT(DISTINCT ?tcc; SEPARATOR="|") AS ?territory_code)
  (SAMPLE(?point) AS ?coordinates)
  (SAMPLE(?gn) AS ?geonames_id) (SAMPLE(?osm) AS ?osm_id)
WHERE {
  VALUES ?item { ' . $values . ' }
  BIND(REPLACE(STR(?item), "http://www.wikidata.org/entity/", "") AS ?wikidata_id)
  ?item rdfs:label ?name . FILTER(LANG(?name) = "en")
  OPTIONAL { ?sitelink schema:about ?item ; schema:isPartOf <https://en.wikipedia.org/> ; schema:name ?enwiki_title . }
  OPTIONAL { ?item wdt:P297 ?own_cc . }
  OPTIONAL { ?item wdt:P17 ?country . ?country wdt:P297 ?parent_cc . FILTER NOT EXISTS { ?country wdt:P576 ?x } }
  BIND(COALESCE(?own_cc, ?parent_cc) AS ?cc)
  # codes of territories the place is inside, e.g. American Samoa for Tutuila (whose
  # country, P17, is the United States)
  OPTIONAL { ?item wdt:P131+ ?territory . ?territory wdt:P297 ?tcc . FILTER NOT EXISTS { ?territory wdt:P576 ?y } }
  OPTIONAL { ?item wdt:P625 ?point . }
  OPTIONAL { ?item wdt:P1566 ?gn . }
  OPTIONAL { ?item wdt:P402 ?osm . }
  OPTIONAL {
    {
      ?item skos:altLabel ?l . FILTER(LANG(?l) = "en")
      BIND(CONCAT("en-alias:", STR(?l)) AS ?tagged)
    } UNION {
      ?item rdfs:label ?l . FILTER(LANG(?l) IN ("zh", "ja"))
      BIND(CONCAT(LANG(?l), ":", STR(?l)) AS ?tagged)
    } UNION {
      { ?item wdt:P37 ?lang . } UNION { ?item wdt:P17/wdt:P37 ?lang . }
      ?lang wdt:P424 ?code .
      ?item rdfs:label ?l . FILTER(LANG(?l) = ?code && ?code != "en")
      BIND(CONCAT(?code, ":", STR(?l)) AS ?tagged)
    }
  }
}
GROUP BY ?wikidata_id ?name ?enwiki_title';
}

//----------------------------------------------------------------------------------------
// Fetch details for ids and write CSV. $country_override maps id => array of country
// codes, used when the list query knows the country better than P17 does (e.g., ADM1
// regions of territories such as Greenland).
function fetch_details($ids, $filename, $country_override = array())
{
	$headings = array('wikidata_id', 'name', 'enwiki_title', 'alternate_names',
		'country_code', 'latitude', 'longitude', 'geonames_id', 'osm_id');

	$out = fopen($filename . '.tmp', 'w');
	fputcsv($out, $headings);

	$count = 0;
	$chunks = array_chunk($ids, CHUNK_SIZE);
	foreach ($chunks as $i => $chunk)
	{
		fwrite(STDERR, "  -- chunk " . ($i + 1) . "/" . count($chunks) . "\n");

		$rows = sparql(details_query($chunk));
		if ($rows === null)
		{
			fclose($out);
			unlink($filename . '.tmp');
			die("Giving up on $filename, existing file left unchanged\n");
		}

		foreach ($rows as $row)
		{
			$id = $row['wikidata_id'];

			// coordinates come as WKT "Point(lon lat)"
			$lat = $lon = '';
			if (isset($row['coordinates'])
				&& preg_match('/Point\(([-0-9.eE]+)\s+([-0-9.eE]+)\)/', $row['coordinates'], $m))
			{
				$lon = $m[1];
				$lat = $m[2];
			}

			$codes = array();
			foreach (array('territory_code', 'country_code') as $k)
			{
				if (!empty($row[$k]))
				{
					$codes = array_merge($codes, explode('|', $row[$k]));
				}
			}
			$cc = join('|', array_unique($codes));
			if (isset($country_override[$id]))
			{
				$cc = join('|', $country_override[$id]);
			}

			fputcsv($out, array(
				$id,
				$row['name'],
				isset($row['enwiki_title']) ? $row['enwiki_title'] : '',
				isset($row['alternate_names']) ? $row['alternate_names'] : '',
				$cc,
				$lat,
				$lon,
				isset($row['geonames_id']) ? $row['geonames_id'] : '',
				isset($row['osm_id']) ? $row['osm_id'] : '',
			));
			$count++;
		}

		sleep(1); // be polite to WDQS
	}

	fclose($out);
	rename($filename . '.tmp', $filename);

	fwrite(STDERR, "  -- wrote $count of " . count($ids) . " ids to $filename\n");
}

//----------------------------------------------------------------------------------------
// Ids from a list query returning ?item and optionally ?cc
function ids_from_query($query, &$country_override)
{
	$rows = sparql($query);
	if ($rows === null)
	{
		die("List query failed\n");
	}

	$ids = array();
	foreach ($rows as $row)
	{
		$id = qid($row['item']);
		$ids[$id] = true;
		if (isset($row['cc']))
		{
			if (!isset($country_override[$id]))
			{
				$country_override[$id] = array();
			}
			if (!in_array($row['cc'], $country_override[$id]))
			{
				$country_override[$id][] = $row['cc'];
			}
		}
	}
	return array_keys($ids);
}

//----------------------------------------------------------------------------------------
function ids_from_file($filename)
{
	$ids = array();
	foreach (file($filename) as $line)
	{
		if (preg_match('/^(Q\d+)/', trim($line), $m))
		{
			$ids[] = $m[1];
		}
	}
	return array_values(array_unique($ids));
}

//----------------------------------------------------------------------------------------

$basedir = dirname(__FILE__);

$datasets = array(
	// current countries and territories, i.e. anything with an ISO 3166-1 code that
	// hasn't been dissolved
	'countries' => array('query' => 'SELECT DISTINCT ?item ?cc WHERE {
  ?item wdt:P297 ?cc .
  FILTER NOT EXISTS { ?item wdt:P576 ?dissolved }
}'),

	// first-level subdivisions of those countries (P150), excluding dissolved ones
	'adm1' => array('query' => 'SELECT DISTINCT ?item ?cc WHERE {
  ?country wdt:P297 ?cc .
  FILTER NOT EXISTS { ?country wdt:P576 ?dissolved }
  ?country wdt:P150 ?item .
  FILTER NOT EXISTS { ?item wdt:P576 ?item_dissolved }
}'),

	// islands over 10 km^2 (area normalised to m^2), plus any listed in islands.txt
	'islands' => array(
		'query' => 'SELECT DISTINCT ?item WHERE {
  ?item wdt:P31/wdt:P279* wd:Q23442 ;
        p:P2046/psn:P2046/wikibase:quantityAmount ?area .
  FILTER(?area > 10e6)
}',
		'file' => 'islands.txt',
	),
	
	// archipelagos and island groups with an English Wikipedia article (many have no
	// area in Wikidata, so we use the article as a sign of notability)
	'archipelagos' => array('query' => 'SELECT DISTINCT ?item WHERE {
  ?item wdt:P31/wdt:P279* wd:Q33837 ; wdt:P625 ?point .
  ?article schema:about ?item ; schema:isPartOf <https://en.wikipedia.org/> .
}'),

	// mountain ranges with an English Wikipedia article
	'mountains' => array('query' => 'SELECT DISTINCT ?item WHERE {
  ?item wdt:P31/wdt:P279* wd:Q46831 ; wdt:P625 ?point .
  ?article schema:about ?item ; schema:isPartOf <https://en.wikipedia.org/> .
}'),

	// rivers longer than 100 km (length normalised to metres). Selecting rivers by
	// English Wikipedia article, as for ranges, times out on WDQS.
	'rivers' => array('query' => 'SELECT DISTINCT ?item WHERE {
  ?item wdt:P31/wdt:P279* wd:Q4022 ;
        p:P2043/psn:P2043/wikibase:quantityAmount ?length .
  FILTER(?length > 100000)
}'),

	// capitals of the countries and territories in countries.csv
	'capitals' => array('query' => 'SELECT DISTINCT ?item ?cc WHERE {
  ?country wdt:P297 ?cc .
  FILTER NOT EXISTS { ?country wdt:P576 ?dissolved }
  ?country wdt:P36 ?item .
}'),

	// hand-picked extras, see extra.txt
	'extra' => array('file' => 'extra.txt'),
);

$wanted = array_slice($argv, 1);
if (empty($wanted))
{
	$wanted = array_keys($datasets);
}

foreach ($wanted as $name)
{
	if (!isset($datasets[$name]))
	{
		die("Unknown dataset: $name\n");
	}

	fwrite(STDERR, "Dataset: $name\n");

	$country_override = array();

	// a dataset can have a query, a file of ids, or both
	$ids = array();
	if (isset($datasets[$name]['query']))
	{
		$ids = ids_from_query($datasets[$name]['query'], $country_override);
	}
	if (isset($datasets[$name]['file']))
	{
		$ids = array_values(array_unique(array_merge($ids, 
			ids_from_file($basedir . '/' . $datasets[$name]['file']))));
	}

	fwrite(STDERR, "  -- " . count($ids) . " ids\n");

	fetch_details($ids, $basedir . '/' . $name . '.csv', $country_override);
}

?>
