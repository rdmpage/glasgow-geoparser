<?php

// Run the geoparser test cases in tests/cases.json.
//
// Usage:
//   php tests/run.php              run all cases
//   php tests/run.php samoa niger  run only these cases (by id)
//   php tests/run.php -v           also show what was found for every case
//
// Each case has a "text" (or a "file" in tests/, for long texts) and any of:
//   "expect": { "matched text": "Q123" }   must be found and resolved to that id; give
//                                          a list of ids if more than one is acceptable
//   "absent": ["text", ...]                must not be found
//   "only": true                           nothing may be found besides "expect"
//   "flags": { "matched text": { "isolated": true, "tied": false, ... } }
//   "known": "why"                         a known problem: failures are reported as
//                                          KNOWN and don't fail the run
//
// Exit status is 1 if any case fails.

$root = dirname(dirname(__FILE__));
require_once($root . '/gazetteer.php');
require_once($root . '/resolve.php');

$verbose = false;
$only_ids = array();
foreach (array_slice($argv, 1) as $arg)
{
	if ($arg == '-v')
	{
		$verbose = true;
	}
	else
	{
		$only_ids[] = $arg;
	}
}

$cases = json_decode(file_get_contents(dirname(__FILE__) . '/cases.json'));
if (!is_array($cases))
{
	fwrite(STDERR, "Couldn't parse tests/cases.json: " . json_last_error_msg() . "\n");
	exit(2);
}

$gazetteer = Gazetteer::load($root . '/gazetteer.json');

$counts = array('PASS' => 0, 'FAIL' => 0, 'KNOWN' => 0, 'FIXED' => 0);

foreach ($cases as $case)
{
	if (!empty($only_ids) && !in_array($case->id, $only_ids))
	{
		continue;
	}

	$text = isset($case->file)
		? file_get_contents(dirname(__FILE__) . '/' . $case->file)
		: $case->text;

	$hits = resolve_hits($gazetteer->flash($text), $text);

	// what was found, by matched text (all mentions of a name resolve the same way)
	$found = array();
	foreach ($hits as $hit)
	{
		$found[$hit->text] = $hit;
	}

	$problems = array();

	$expect = isset($case->expect) ? (array)$case->expect : array();
	foreach ($expect as $name => $ids)
	{
		$ids = (array)$ids;
		if (!isset($found[$name]))
		{
			$problems[] = "\"$name\" not found";
		}
		elseif (!in_array($found[$name]->thing->wikidata_id, $ids))
		{
			$problems[] = "\"$name\" resolved to " . $found[$name]->thing->wikidata_id
				. " (" . $found[$name]->thing->name . "), expected " . join(' or ', $ids);
		}
	}

	if (isset($case->absent))
	{
		foreach ($case->absent as $name)
		{
			if (isset($found[$name]))
			{
				$problems[] = "\"$name\" found but should not be";
			}
		}
	}

	if (!empty($case->only))
	{
		foreach ($found as $name => $hit)
		{
			if (!isset($expect[$name]))
			{
				$problems[] = "unexpected \"$name\" (" . $hit->thing->wikidata_id . " "
					. $hit->thing->name . ")";
			}
		}
	}

	if (isset($case->flags))
	{
		foreach ($case->flags as $name => $flags)
		{
			if (!isset($found[$name]))
			{
				$problems[] = "\"$name\" not found (needed for flags)";
				continue;
			}
			foreach ($flags as $flag => $value)
			{
				$actual = !empty($found[$name]->resolution->$flag);
				if ($actual !== $value)
				{
					$problems[] = "\"$name\" $flag is " . ($actual ? 'true' : 'false')
						. ", expected " . ($value ? 'true' : 'false');
				}
			}
		}
	}

	$known = isset($case->known);
	if (empty($problems))
	{
		$status = $known ? 'FIXED' : 'PASS';
	}
	else
	{
		$status = $known ? 'KNOWN' : 'FAIL';
	}
	$counts[$status]++;

	echo str_pad($status, 6) . ' ' . $case->id;
	if ($status == 'FIXED')
	{
		echo '  (now passes: remove "known" from this case)';
	}
	echo "\n";

	if ($status != 'PASS')
	{
		if (isset($case->note))
		{
			echo "       " . $case->note . "\n";
		}
		if ($known)
		{
			echo "       known: " . $case->known . "\n";
		}
		foreach ($problems as $p)
		{
			echo "       - $p\n";
		}
	}

	if ($verbose || $status == 'FAIL')
	{
		foreach ($hits as $hit)
		{
			$r = $hit->resolution;
			$flags = array();
			foreach (array('tied', 'isolated', 'explicit_parent') as $f)
			{
				if (!empty($r->$f))
				{
					$flags[] = $f;
				}
			}
			echo "         found \"" . $hit->text . "\" -> " . $hit->thing->wikidata_id
				. " " . $hit->thing->name . " [" . join('/', $hit->thing->country_codes) . "]"
				. " candidates=" . $r->candidates
				. (empty($flags) ? '' : ' ' . join(' ', $flags)) . "\n";
		}
	}
}

echo "\n";
$summary = array();
foreach ($counts as $k => $v)
{
	if ($v > 0)
	{
		$summary[] = "$v " . strtolower($k);
	}
}
echo join(', ', $summary) . "\n";

exit($counts['FAIL'] > 0 ? 1 : 0);

?>
