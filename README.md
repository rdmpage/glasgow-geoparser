# Glasgow Geoparser

A simple tool to [geoparse](https://en.wikipedia.org/wiki/Toponym_resolution) using a gazetteer derived from Wikidata, combined with FlashText search. 

Typically geoparsing involves taking a body of text and undertaking the following two steps:
- using [Named-entity recognition (NER)](https://en.wikipedia.org/wiki/Named-entity_recognition) to identity named entities in the text (e.g., place names, people names, etc.)
- using a gazetteer of geographic names (e.g., [GeoNames](http://www.geonames.org) try and match the place names found by NER.

An example of such a parser is the [Edinburgh Geoparser](https://www.ltg.ed.ac.uk/software/geoparser/) (which the name “Glasgow Parser” is a play on). Typically geoparsing software can be large and tricky to install, especially if you are looking to make your installation publicly accessible. Geoparsing services seem to have a short half-life (e.g., [Geoparser.io](https://geoparser.io), perhaps because they are so useful they quickly get swamped by users.

Bearing this in mind, the approach I’ve taken here is to create a very simple geoparser that is focussed on fairly large areas, especially those relevant to biodiversity, and is aimed at geoparsing text such as abstracts of scientific papers. It is not intended to be used to parse locality data for specimens, for example. For that level of granularity I think GBIF is probably the best gazetteer we have (see [GBIF Geocoder](https://rdmpage.github.io/gbif-geocoder)).

To create the Glasgow Geoparser I fetch localities from Wikidata and create a CSV file with basic data including names and geographic coordinates, along the lines of [wikidata-gazetteer
Public](https://github.com/Wikidata-Gazetteer/wikidata-gazetteer) but with fewer terms, and with a much smaller subset of Wikidata. Once this data is assembled I parse it and create a table of names (originally a trie). This makes it easy to quickly test for any string whether it occurs in the dataset. I use the FlashText algorithm to parse a block of text and extract all string that match names in the dataset. 


## Wikidata

I use a series of SPARQL queries to generate CSV files of localities that I consider to be most likely to appear in the abstracts of articles relevant to biodiversity (e.g., taxonomic papers). The data fields are:

key | value
-- | --
wikidata_id | Wikidata id (QID)
name | English name
enwiki_title | title of English Wikipedia article
alternate_names | names in other languages, synonyms
country_code | ISO country code (e.g., FR)
latitude | latitude in decimal degrees
longitude | longitude in decimal degrees
geonames_id | id in GeoNames
osm_id | id in OpenStreetMap

For some queries Wikidata times out, so we use two queries. The first finds a set of ids that match a query (e.g., islands > 10 km<sup>2</sup> in area), then `wikidata.php` chunks the set of ids into smaller pieces and runs a details query for each chunk. In other words, we are simply asking for properties of a known id. This approach also enable us to have a list of localities that might not match a simple query (e.g., countries) but which is of interest.


## FlashText

The algorithm for locating geographic names in text is described in a paper by [Vikash Singh](https://github.com/vi3k6i5).

> Singh, V. (2017). Replace or Retrieve Keywords In Documents at Scale. CoRR, abs/1711.00046. http://arxiv.org/abs/1711.00046

FlashText walks along the text once, and at each word start finds the longest name that begins there and ends at a word boundary. The first version of this project stored names in a [trie](https://en.wikipedia.org/wiki/Trie), using [Trie tree (prefix tree) detailed-PHP code implementation](https://www.programmerall.com/article/4530755185/) as a starting point, modified following the Python code given in the article by Vikash Singh. Once the gazetteer grew to ~8,000 places and ~40,000 names the trie (a PHP object per character) took 366 MB to load, so `gazetteer.php` now keeps names in a hash table and, at each word start, tries the longest run of words first. The matches are the same; loading takes ~35 MB and a few hundredths of a second.

The gazetteer is stored in `gazetteer.json`, one JSON object per line (a header, then one line per place, then one line per name with the ids of the places it may refer to), sorted so that rebuilding after small data changes gives small diffs.

## Output

The output of the algorithm is a list of all the strings in the text that match geographic names in the gazetteer. This can be easily converted into GeoJSON for display.


## Build database

Datasets are created in the `wikidata` folder by `php wikidata.php` (or `php wikidata.php countries adm1` to rebuild only some). Each dataset is a list of Wikidata ids, either from a SPARQL query (countries: anything with an ISO 3166-1 code that hasn't been dissolved; adm1: their first-level subdivisions; islands over 10 km²; archipelagos with an English Wikipedia article; capitals of countries and territories) or from a text file (`islands.txt`, `extra.txt`), followed by a details query run in chunks.

Alternate names are tagged with their language (e.g. `pt:Amazonas`, `en-alias:State of Amazonas`). Only English aliases, Chinese and Japanese labels, and labels in the official language(s) of the place or its country are fetched. Labels in other languages caused false matches (e.g., the German label "Western" for several "Western Province"s).

Run `php build-gazetteer.php` in the root folder to build `gazetteer.json`. It adds the English name, the English Wikipedia title (minus any disambiguation), short forms of administrative names ("Amazonas Department" → "Amazonas"), and alternate names, except those that are lower case, shorter than four characters, made only of generic words ("Western", "Central"), or listed in `wikidata/stopnames.txt`.

Matching is case-sensitive (so ordinary words such as "chad" don't match), but words in all capitals are converted to title case first, so headings such as "INSECTS OF SAMOA" still match. A name directly followed by a feature word such as Reserve, Park, River, Lake, Basin or Hills, or preceded by Lake, Mount, Mt., Rio or "Gulf of", is skipped, because it is probably part of a longer name that isn't in the gazetteer ("Faro Game Reserve" is not Faro District in Portugal; "Lake Victoria" is not the Australian state). The word lists are in `gazetteer.php`.

## Resolving ambiguous names

Many names match more than one place ("Amazonas" is in Brazil, Colombia, Peru and Venezuela). The gazetteer keeps every candidate, and `resolve.php` picks one using the other names in the text:

- each name votes for the countries and continents of its candidates (an ambiguous name splits its vote)
- other names nearby on the map add support that decays with distance
- a name immediately followed by a country, as in "Amazonas, Colombia" or "Sabah (Malaysia)", strongly favours the candidate in that country

Each result gets a `resolution` object with the number of candidates, a score, the alternatives, and flags: `tied` (context didn't decide), `isolated` (little support from the rest of the text, possibly a false positive), and `explicit_parent`. ## Tests

`php tests/run.php` runs the cases in `tests/cases.json` (long texts are in `tests/texts/`) and exits with status 1 if any fail. Add `-v` to see everything found, or give case ids to run only those (`php tests/run.php samoa udzungwa`). Each case gives the text and what should be found, as Wikidata ids:

```json
{
  "id": "explicit-parent",
  "note": "\"X, Country\" decides between Colombia and Peru",
  "text": "Specimens were collected in Amazonas, Colombia, near the border with Peru.",
  "expect": { "Amazonas": "Q44724", "Colombia": "Q739", "Peru": "Q419" },
  "flags": { "Amazonas": { "explicit_parent": true } }
}
```

Optional fields: `absent` (names that must not be found), `only` (nothing else may be found), `flags` (`tied`, `isolated`, `explicit_parent`), a list of ids where more than one answer is acceptable, and `known` for known problems, which are reported but don't fail the run. Run the tests after rebuilding the gazetteer.


## Queries


### Countries

### ADM1 areas

### Large islands



SELECT * WHERE {
  ?item wdt:P31 wd:Q23442.
  
  ?item wdt:P2046 ?area .
  #FILTER(?area > 100000) .
  
  
}
LIMIT 10




## Examples to work through


https://www.biodiversitylibrary.org/part/270384

https://www.biodiversitylibrary.org/page/56235889

Note that we need to remove line breaks, and also we get hits in Africa and New Guinea(!)

> Richards, S.J., Oliver, P., Brown, R.M.: A new scansorial species of Platymantis (Anura: Ceratobatrachidae)...  (plate 1)  Guinea, New Britain Island, East New Britain  Province, Vouvou Camp: SAMA R64805.  Platymantis caesiops Kraus, Allison, 2009  Material examined: 2 specimens, Papua New  Guinea, New Britain Island, East New Britain  Province, Vouvou Camp: SAMA R10730, 10732.  Platymantis cheesmanae Parker, 1940  Material examined: 3 specimens, Indonesia,  Cyclops Mountains, Wambena Camp: SJR 6212,  6201, 6204.  Platymantis citrinospilus Brown, Richards,  Broadhead, 2013  Material examined: 4 specimens, Papua New  Guinea, New Britain Island, East New Britain  Province, Nakanai Mountains, Tompoi Camp, 1700  m above sea level: SAMA R64758 (holotype), SAMA  R64756, R64757, PNGNM 24042 (paratypes).  Platymantis desticans Brown, Richards, 2008  Material examined: 4 specimens, Solomon  Islands, Isabel Province, Barora Faa Island, (off  the western tip of Isabel Island): SAMA R56849  (holotype), and SAMA R56850-52 (paratypes).  Platymantis gillardi Zweifel, 1960  Material examined: 17 specimens, Papua New  Guinea, Bismarck Archipelago, New Britain Island,  West New Britain Province, S coast, ca 7 mi NW  Pomugu, Kandrian: CAS-SU 22877-78; Papua  New Guinea, West New Britain Province, northern  Nakanai Mountains, ridge between the Ivule and  Sigole rivers on the northern edge of the Nakanai  Plateau: UWZM 23787-96, 23799-800; East New  Britain Province, Vouvou Camp: SAMA R64801-02.  Platymantis guppyi (Boulenger, 1884)  Material examined: 59 specimens, Papua New  Guinea, Bougainville Island, Bougainville Province, Camp Torokina: USNM 120852-53; Kunua: MCZ-A 38628, 38632-33, 38635, 38638-39, 38664-  666, 38668, 38674, KU 93736-40, 98159-65,  98468; Melilup: MCZ-A 38629, 38659-60, 38667,  38669-72, 59498-501; Mutahi: CAS 106553-  106565; Solomon Islands, Barora Faa Island (near  Isabel Island): SAMA R56839, 56840; Guadalcanal Island, Tadai District, Mt. Austen, Barana Village:  KU 307359, 307375-76, 307381, 307384-86.  Platymantis latro Richards, Mack, Austin, 2007  Material examined: 18 specimens, Papua New  Guinea, Admiralty Islands, Manus Province, Manus Island: KU 93750-54; Chachuau Camp near Tulu  1 Village: SAMA R62819 (holotype), UPNG 10051,  SAMA R62820; Natnewai Camp: SAMA R62826;  Lorengau: UPNG 10052-54, SAMA R62821-23;  Rambutyo Island, Penchal Village: SAMA R62827;  Los Negros Island, Salami Village: SAMA R62828-  29 (paratypes).  Platymantis macrops (Brown, 1965)  Material examined: 4 specimens, Solomon  Islands, North Solomons, Bougainville Island,  Bougainville Province, Kunua: MCZ-A 38195-96  (paratypes); Aresi, S. of Kunua: MCZ-A 41864  (holotype); Matsiogu: MCZ-A 78820.  Platymantis macrosceles Zweifel, 1975  Material examined: 4 specimens, Papua New  Guinea, West New Britain Province, Ti, Nakanai  Mountains (central New Britain): BPBM 1005  (holotype); Nakanai Mountains, ridge between  the Ivule and Sigole Rivers: UWZM 23721, UPNG  10007; Papua New Guinea, East New Britain  Province, Vouvou Camp: SAMA R64815.  Platymantis magnus Brown, Menzies, 1979  Material examined: 4 specimens, Papua New  Guinea, New Ireland Island, New Ireland Province,  W. Coast, approx. 88 km S Kavieng (“Madina  High School area”): CAS 143640, (holotype); CAS  143639 (paratype); Utu, 1 km S, 5 km E Kavieng:  MCZ-A 92671-72 (paratypes).  Platymantis mamusiorum Foufopoulos, Brown,  2004  Material examined: 2 specimens, Papua New  Guinea, West New Britain Province, northern  Nakanai Mountains, ridge between the Ivule and  Sigole rivers on the northern edge of the Nakanai  Plateau (05°33.112’S, 151°04.269’E): UWZM  23720 (holotype), UWZM 23719, 23722, UPNG  9992 (Paratypes); Papua New Guinea, East New  Britain Province, Vouvou Camp: SAMA R64713-14.  Platymantis man us Kraus, Allison, 2009  Material examined: 2 specimens, Papua New  Guinea, Admiralty Islands, Manus Province, Manus Island, lorengau, MCZ-A 87512 (holotype), 87513  (paratopotype)  Platymantis mimicus Brown, Tyler, 1968  Material examined: 6 specimens, Papua New  Guinea, Bismarck Archipelago, New Britain Island,  West New Britain Province, ca 18 mi S of Talasea,  Numundo Plantation on Willaumez Peninsula: CAS-

### Broke original trie code

"Cocirculation of Rio Negro Virus (RNV) and Pixuna Virus (PIXV) in Tucumán province, Argentina" https://pubmed.ncbi.nlm.nih.gov/20497404/ https://doi.org/10.1111/j.1365-3156.2010.02541.x

> Venezuelan equine encephalitis complex includes viruses considered emerging pathogens for humans and animals in the Americas. Two members of this complex have been detected previously in Argentina: Rio Negro Virus (RNV), detected in mosquitoes from Chaco province and rodents from Formosa province, and Pixuna Virus (PIXV), detected in mosquitoes from Chaco province. To carry out surveillance studies in other parts of the country, detection of a 195-bp fragment of alphaviruses by RT-nested PCR was performed in mosquito samples from San Miguel de Tucumán city. Four pools resulted positive and three were sequenced. Two amplicons grouped with RNV and one with PIXV. This is the first report of viral activity of members of the Venezuelan equine encephalitis complex in north-eastern Argentina.

For one extracted point we had no data, which broke the GeoJSON export. Fixed https://github.com/rdmpage/glasgow-geoparser/commit/3327f6393a68b0822b2be3f5e0cb197ab823e3a6
