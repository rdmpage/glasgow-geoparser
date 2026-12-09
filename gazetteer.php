<?php

// Find place names in text, FlashText style.
//
// See https://arxiv.org/abs/1711.00046 "Replace or Retrieve Keywords In Documents at
// Scale". FlashText walks the text once, and at each word start finds the longest
// keyword that begins there and ends at a word boundary. The original implementation
// stores keywords in a character trie; here they are in a hash table instead, and at
// each word start we try the longest run of words first (up to the most words in any
// name). The matches are the same, but memory is far smaller: a PHP object per trie
// node made the old trie take hundreds of MB once the gazetteer grew.
//
// Data (gazetteer.json, made by build-gazetteer.php) is one JSON object per line:
//   line 1:   {"max_words": n, "max_chars": n}
//   then:     {"place": {...}}        one per place
//   then:     {"name": "...", "ids": ["Q..", ...]}   one per name

error_reporting(E_ALL);

mb_internal_encoding("UTF-8");

//----------------------------------------------------------------------------------------
class Gazetteer
{
	var $places = array();   // id => place object
	var $names = array();    // name => array of place ids
	var $max_words = 1;      // most words in any name
	var $max_chars = 1;      // most characters in any name (for text without word breaks)

	var $has_wordbreaks = true;

	//------------------------------------------------------------------------------------
	static function load($filename)
	{
		$g = new Gazetteer();

		$handle = fopen($filename, 'r') or die("couldn't open $filename");
		while (($line = fgets($handle)) !== false)
		{
			$obj = json_decode($line);
			if (!$obj)
			{
				continue;
			}
			if (isset($obj->name))
			{
				$g->names[$obj->name] = $obj->ids;
			}
			elseif (isset($obj->place))
			{
				$g->places[$obj->place->wikidata_id] = $obj->place;
			}
			elseif (isset($obj->max_words))
			{
				$g->max_words = $obj->max_words;
				$g->max_chars = $obj->max_chars;
			}
		}
		fclose($handle);

		return $g;
	}

	//------------------------------------------------------------------------------------
	// Add a place under a list of names (used when building)
	function add($place, $names)
	{
		$id = $place->wikidata_id;
		$this->places[$id] = $place;

		foreach ($names as $name)
		{
			// names are matched with whitespace collapsed to single ordinary spaces,
			// so store them that way (Wikidata labels sometimes have double or 
			// non-standard spaces)
			$name = trim(preg_replace('/[\s\p{Z}]+/u', ' ', $name));
			if ($name === '')
			{
				continue;
			}
			
			if (!isset($this->names[$name]))
			{
				$this->names[$name] = array();
			}
			if (!in_array($id, $this->names[$name]))
			{
				$this->names[$name][] = $id;
			}

			$this->max_words = max($this->max_words, count($this->words($name)));
			$this->max_chars = max($this->max_chars, mb_strlen($name));
		}
	}

	//------------------------------------------------------------------------------------
	// Write in the line-per-record format described above, sorted so that rebuilding
	// with small changes to the data gives small diffs
	function save($filename)
	{
		$flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

		$out = fopen($filename, 'w');
		fwrite($out, json_encode(array('max_words' => $this->max_words,
			'max_chars' => $this->max_chars), $flags) . "\n");

		$ids = array_keys($this->places);
		sort($ids, SORT_NATURAL);
		foreach ($ids as $id)
		{
			fwrite($out, json_encode(array('place' => $this->places[$id]), $flags) . "\n");
		}

		$names = array_keys($this->names);
		sort($names, SORT_STRING);
		foreach ($names as $name)
		{
			fwrite($out, json_encode(array('name' => (string)$name,
				'ids' => $this->names[$name]), $flags) . "\n");
		}
		fclose($out);
	}

	//------------------------------------------------------------------------------------
	function is_word_character($char)
	{
		// If language has word breaks then test for word character,
		// otherwise return false
		if ($this->has_wordbreaks)
		{
			return preg_match('/[\p{L}\p{M}0-9\-\']/u', $char);
		}
		else
		{
			return false;
		}
	}

	//------------------------------------------------------------------------------------
	// Words in a name, as runs of word characters
	function words($name)
	{
		preg_match_all('/[\p{L}\p{M}0-9\-\']+/u', $name, $m);
		return $m[0];
	}

	//------------------------------------------------------------------------------------
	// Matching is case-sensitive, which keeps ordinary words ("chad", "per") from
	// matching, but misses names in all-caps headings ("INSECTS OF SAMOA"). So we
	// rewrite all-caps words in title case before matching, keeping small connecting
	// words lower case. Each word keeps its length, so match offsets still refer to the
	// original text.
	function normalise_case($text)
	{
		$small = array('of', 'and', 'the', 'de', 'del', 'da', 'do', 'dos', 'das', 'la',
			'las', 'los', 'le', 'les', 'du', 'des', 'et', 'y', 'e', 'au', 'aux', 'van', 'von');

		return preg_replace_callback(
			'/(?<!\p{L})\p{Lu}[\p{Lu}\-\']*\p{Lu}(?!\p{L})/u',
			function ($m) use ($small)
			{
				$word = $m[0];
				$parts = preg_split('/([\-\'])/u', mb_strtolower($word), -1, PREG_SPLIT_DELIM_CAPTURE);
				foreach ($parts as $i => $part)
				{
					if ($part != '-' && $part != "'" && !in_array($part, $small))
					{
						$parts[$i] = mb_convert_case($part, MB_CASE_TITLE);
					}
				}
				$converted = join('', $parts);
				return (mb_strlen($converted) == mb_strlen($word)) ? $converted : $word;
			},
			$text);
	}

	//------------------------------------------------------------------------------------
	// Find place names in text. Returns a list of hits, each with the matched text, its
	// character offsets [start, end), and the list of candidate places.
	function flash($text)
	{
		$hits = array();

		// If string has Han characters then assume it has no word breaks
		$this->has_wordbreaks = !preg_match('/\p{Han}+/u', $text);

		$normalised = $this->normalise_case($text);
		$chars = mb_str_split($normalised);
		$n = count($chars);

		// Token boundaries: with word breaks a token is a run of word characters,
		// otherwise every character is a token. Names start at a token start and end at
		// a token end.
		$starts = array();
		$ends = array();
		if ($this->has_wordbreaks)
		{
			$in_word = false;
			for ($i = 0; $i < $n; $i++)
			{
				$w = $this->is_word_character($chars[$i]);
				if ($w && !$in_word)
				{
					$starts[] = $i;
				}
				if (!$w && $in_word)
				{
					$ends[] = $i;
				}
				$in_word = $w;
			}
			if ($in_word)
			{
				$ends[] = $n;
			}
			$max_tokens = $this->max_words;
		}
		else
		{
			for ($i = 0; $i < $n; $i++)
			{
				if (!preg_match('/\s/u', $chars[$i]))
				{
					$starts[] = $i;
					$ends[] = $i + 1;
				}
			}
			$max_tokens = $this->max_chars;
		}

		$num_tokens = count($starts);
		$t = 0;
		while ($t < $num_tokens)
		{
			$found = false;

			// longest first
			for ($k = min($max_tokens, $num_tokens - $t); $k >= 1; $k--)
			{
				$start = $starts[$t];
				$end = $ends[$t + $k - 1];

				// A name may end in punctuation, e.g. "Genovesa I.", so also try
				// extending the match over punctuation that directly follows (longest
				// first)
				$extra = 0;
				if ($this->has_wordbreaks)
				{
					while ($end + $extra < $n && $extra < 3
						&& preg_match('/[^\s\p{L}\p{M}0-9]/u', $chars[$end + $extra]))
					{
						$extra++;
					}
				}

				$candidate = null;
				for ($e = $extra; $e >= 0; $e--)
				{
					// treat any run of whitespace (e.g., line breaks in text from PDFs)
					// as a single space
					$s = preg_replace('/[\s\p{Z}]+/u', ' ', join('', array_slice($chars, $start, $end + $e - $start)));
					// a match that ends in punctuation must still end at a word boundary
					$next = $end + $e;
					if ($e > 0 && $next < $n && $this->is_word_character($chars[$next]))
					{
						continue;
					}
					if (isset($this->names[$s]))
					{
						$candidate = $s;
						$end += $e;
						break;
					}
				}

				if ($candidate !== null)
				{
					$hit = new stdclass;
					$hit->text = $candidate;
					$hit->offsets = array($start, $end);
					$hit->candidates = array();
					foreach ($this->names[$candidate] as $id)
					{
						$hit->candidates[] = $this->places[$id];
					}
					$hits[] = $hit;

					$t += $k;
					$found = true;
					break;
				}
			}

			if (!$found)
			{
				$t++;
			}
		}

		return $hits;
	}
}

?>
