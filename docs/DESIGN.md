# Fast Site Search: design

`Language`, `Indexing`, `Searching` and `Administration` are built. `Insights` (statistics) is not.

## Goal

The fastest and most relevant search that a WordPress site can run in its own database, without an outside service. Both
are claims to prove, so every number here is measured, and the rules for ranking are the ones that measured best.
`bin/benchmark` repeats the measurements on any computer.

Out of scope: search forms, results templates, PDF and Office files, telemetry.

## Measurements

Made on 2026-12-28 with WordPress 7.2, PHP 8.5 and MariaDB 10.11 with 128 MB of memory, on a desktop computer.

### Relevance

nDCG@10 [1] over searches whose right answers people have judged: 1 is a perfect order, 0 finds nothing. The collections are
from BEIR [1], with the same searches for each column.

| Collection | Posts | Searches | WordPress | `FULLTEXT` of MariaDB | This plugin |
|---|---|---|---|---|---|
| nfcorpus, food and health | 3,633 | 250 | .174 | .273 | **.317** |
| scifact, scientific claims | 5,183 | 250 | .008 | .541 | **.696** |
| fiqa, questions about money | 57,638 | 250 | .005 | .092 | **.272** |
| trec-covid, scientific abstracts | 171,332 | 50 | .424 | .309 | **.617** |

WordPress asks for every word, so whole sentences rarely find anything. That is why it does so badly on scifact and fiqa.

These collections have titles and texts only, in English. They say nothing about how much categories or custom fields should
count, or about other languages. Other search plugins have not been measured.

### Speed

Each time is for a whole `WP_Query` of ten results without any cache, on the 171,332 posts of trec-covid:

| | Median, ms | Slowest, ms | WordPress, median, ms |
|---|---|---|---|
| A rare word | 2.3 | 3.0 | 1,112 |
| A word in 900 to 3,400 posts | 3.4 | 5.8 | 1,234 |
| One of the 20 most common words | 14 | 28 | 1,239 |
| Two of them | 17 | 20 | 1,428 |
| A common and a rare word | 9.7 | 17 | 1,417 |
| Eight words | 43 | 60 | 1,367 |
| The first two letters of a word | 33 | 89 | 642 |
| A misspelled word | 5.5 | 7.4 | 1,293 (finds nothing) |
| Three words that nobody has | 3.0 | 3.0 | 1,119 |
| A common word, in one category | 23 | 40 | 1,323 |
| A common word, in one year | 31 | 48 | 488 |
| A common word, newest first | 81 | 185 | 1,052 |
| A common word, page 50 | 14 | 28 | 1,098 |
| The 20 most common words together | 193 | 193 | 1,288 |

The last row is the slowest search found. None of these took more than 41 MB of memory, or more than 1 MB on a site with 3,633
posts.

The first index of them takes about 135 seconds and 420 MB. For 57,638 posts it is 43 seconds, and for 3,633 it is 10.

## Bounded contexts

| Context | Its job | Its language |
|---|---|---|
| `Language` | Turns text into terms, the same way for posts and for searches | Word, term, stem, tokenizer, analysis |
| `Indexing` | Keeps an index equal to what the site's visitors may read | Document, field, corpus, blueprint, generation, stage, change, failure |
| `Searching` | Ranks posts for what somebody typed | Phrase, clause, reading, closeness, engine, weight, requirement, eligibility, ranking |
| `Administration` | Lets an owner set the search and see what that does | Setting, status, preview, in the words of WordPress: categories, pages, products |
| `Insights` (later) | Shows owners what visitors look for and don't find | Search record |

How they relate, from upstream to downstream:

| Upstream | Downstream | Relationship |
|---|---|---|
| WordPress | `Indexing` | Anticorruption layer. `Infrastructure` turns posts, terms and custom fields into documents, and what the site has registered into a corpus. |
| `Language` | `Indexing`, `Searching` | Shared kernel. Both must cut words and budget typo edits (`Typos`) in exactly the same way, or nothing is found. It is small and pure, and each index remembers which analysis it was made with. |
| `Indexing` | `Searching` | Customer and supplier, through published contracts: `Indexing\Application\Contracts\IndexReader` and `Field` (names such as `title` and `meta:_sku`). How the index is stored is not part of it. |
| WordPress | `Searching` | Conformist. A search is whatever `WP_Query` says it is, and its conditions are taken as they are written. |
| `Indexing`, `Searching` | `Administration` | Customer and supplier, through two contracts: `IndexManagement` and `SearchTuning`. `Administration\Domain` holds only the rules for classifying and warning about custom fields (`CustomField`, `ValueKind`). |
| `Searching` | `Insights` | Published events, once `Insights` exists. |

`Searching` has ports of its own, `Dictionary`, `Occurrences` and `Eligibility`. Their adapters translate the contract into
its own words: an indexed term becomes a `KnownTerm`, and an occurrence gets a meaning. `Shared` holds the database
connection and the lock. It has no rules, and Domain and Application may not use it.

`Indexing` and `Searching` are separate because they change for different reasons and mean different things by the same word:
to one a term is something that a document holds, to the other something that a visitor may have meant.

### Where the rules are

- **`IndexState` is the one aggregate.** It decides which generation of the index answers searches, when a new one is needed,
  and whether that one may take over. It is loaded and saved as a whole, through `IndexStates`.
- **The index is a projection of the posts.** It can be thrown away and made again, so it is not an aggregate and doesn't
  pretend to be one.
- **`Interpreter`, `Requirement`, `Relevance` and `Spelling`** hold the rules of `Searching`. Ranking is plain PHP that needs no
  database, so it is tested by itself.
- **`Corpus`** says what is indexed. Reading posts and deciding whether the index can answer a search both go by it.
- **`Tuning` and `Selection`** are what an owner has set: the first belongs to `Searching` and works at once, the second to
  `Indexing` and needs a new index. Both keep only what differs from the defaults, so better defaults and post types that
  come later reach every site.
- Domain and Application are pure PHP. `tests/ArchitectureTest.php` reads every file and fails when a layer or a context uses
  what it must not, even through an import, a callable or a function's name as text.

### Another database

The index is behind the ports of `Indexing` (`Storage`, `Index`, `Draft`) and its contract, so one in PostgreSQL would be another
set of adapters. That is not all: `Searching\Infrastructure` reads conditions that WordPress wrote for MySQL, and WordPress
itself needs a translation layer to run on PostgreSQL. Nothing of this is built.

## The index

Each index is a *generation* with its own tables, `wp_fast_site_search_<number>_…`:

| Table | Primary key | Holds |
|---|---|---|
| `terms` | `term` | Every term with its stem, and how many posts have it |
| `postings` | `term, first_post` | Where each term occurs: blocks of post IDs, fields, counts and lengths, packed |
| `nearby` | `place` | Terms that are spelled alike, by what is left of them without a letter or two |
| `posts` | `post_id` | What the index has of each post, so that it can be taken out again |
| `fields`, `kinds` | `id` | Names of fields, and of post types with statuses, with totals |
| `changes` | `post_id` | Posts that changed and wait, and those that failed with the reason |
| `drafts` | `slice, source, part` | What a new index has read and not sorted yet |

**Why packed blocks.** With a row for each occurrence, a search for a common word reads hundreds of thousands of rows. Blocks
that PHP scores were 10 to 25 times as fast as the best SQL statement found, with the same ten results, and the postings of
the largest collection take 193 MB instead of 692.

**Weights are not in the index.** They belong to the engine, so changing one works at once.

### Making a new index

An index is made to a *blueprint*: post types, statuses, taxonomies, custom fields, language, stemmer and layout. When the site
wants another one, a new generation is made while the old one goes on answering:

1. **Read** all posts, and write their terms to `drafts` in the order they come.
2. **Sort** them, one slice of the alphabet at a time, and write every posting once, in the order of its key.
3. **Catch up** with the posts that changed meanwhile.
4. **Take over**, unless more than 1 % of the posts failed. Then the old tables go.

Writing each post straight into the final tables would touch pages all over the index. With an index nine times as large as
the database's memory, 48,536 posts were not done after 500 seconds that way. This way takes 54.

It can be interrupted at any point, and goes on from there.

### Keeping up

A post that is saved is indexed right after the response is sent. Many at once wait in `changes`, which WP-Cron and WP-CLI
work through.

- **An edit during indexing is not lost.** Each change has a revision, and only the revision that was read is ticked off.
- **A post is replaced completely or not at all**, in one transaction. If the connection breaks at a moment that leaves this
  in doubt, the index is made again.
- **One process at a time** writes. It holds a lease that it keeps renewing, so a process that dies blocks others for two
  minutes at most, and one that comes back too late notices that another has taken over.
- **A post that fails holds up nothing.** It is set aside with the reason, which `wp fast-site-search status` shows, and is
  tried again within the hour.
- **Changes behind WordPress's back** (imports, SQL) are found by comparing all posts with the index once a day.
- **If the tables are gone**, for example because the site was copied without them, WordPress answers until they are back.

## A search, step by step

1. Cut the search into words, with `Language`. At most 20 count.
2. Look up which terms of the site each word may mean: the word itself, other forms of it, synonyms, and for the last word
   those that begin with it. A term that is less near is worth less.
3. For a word that the site doesn't have, look for terms that are spelled alike. If there are none, it is ignored.
4. Rank the posts that have every word. If they are fewer than 30, rank those that have any. The very common words that
   WordPress lists for each language are never required.
5. Leave out what the rest of the `WP_Query` doesn't want: categories, dates, authors, custom fields.
6. Hand the page to `WP_Query`, which checks its posts against the query once more.

### What `WP_Query` decides and what the index does

Everything in a query except the text keeps its meaning, whoever wrote it. Post type and status are in the index. The other
conditions are asked, as WordPress wrote them, about the posts that were found. Up to 1,000 posts are looked up by ID. For
more, one query brings all matching posts as a bitmap: 2.2 MB for 171,332 posts, where a list took up to 120.

A condition that a joined table decides, such as a category, is answered without the posts table. That table holds the texts,
and reading many of its rows is by far the slowest part of a search. The time for the condition alone, for 171,332 posts:

| | With the posts table | As it is |
|---|---|---|
| One of five categories | 1,140 ms | 6 ms |
| Not in a category | 485 ms | 53 ms |
| One year | 405 ms | 19 ms |
| One author | 440 ms | 26 ms |
| A price | 830 ms | 38 ms |

### What differs from WordPress

`tests/WordPress/SameAsWordPressTest.php` runs the same searches both ways. For whole words that are spelled right the
results are the same posts, except:

- When few posts have all the words, posts with only some of them follow. WordPress shows only the first kind.
- WordPress finds "art" in "start". This plugin finds the beginnings of words, and only for the last word.
- Nobody finds private posts or posts with a password, not even those who may read them. The index leaves both out, so that no
  result, count or correction can give away what is in them.
- Posts that the owner's filters leave out of the index are not found.

WordPress still answers what the index can't: searches in the admin and from the editor, for drafts or media, for a "quoted
phrase", with an -excluded word, and for post types that are not indexed.

### Ranking

BM25F [2]: the weights apply to the counts of a word in each field *before* they are combined, so a word in both title and
content is not counted twice at full value. What was changed because it measured better (nDCG@10):

| | nfcorpus | scifact | fiqa | trec-covid |
|---|---|---|---|---|
| First version | .294 | .635 | .187 | .545 |
| A title worth 5 and less preference for short ones, terms marked down for being less near after saturation, 20 words, all words only if 30 posts have them, unknown words ignored | .310 | .702 | .264 | .598 |

Measured and not used:

- **Porter's second stemmer** ranks .001 to .009 worse than his first, which is within chance.
- **Posts with more of the words always first** is significantly worse on two of three collections.

### Typos

About 80 % of misspellings are one wrong, missing, extra or swapped letter [3]. If two words are one such mistake apart, taking
one letter out of each at most leaves the same text. `nearby` lists all terms by what is left of them, so finding those near a
word is a few lookups by key [4]. PHP then orders them by edit distance, and by how common they are.

The word that was probably meant then stands for its other forms too, as if it had been typed right: "jaket" finds "jackets".
Without that, a typo cost more than it had to. With one made-up typo in each search, nDCG@10 went from .303 to .308 on
nfcorpus (p = .002), from .673 to .677 on scifact (p = .05) and from .556 to .559 on trec-covid (p = .34, so within chance).
It takes about 1 ms more for each misspelled word on the 171,332 posts of trec-covid, which the table above doesn't have yet.

One mistake is looked for in words of four to seven letters, up to two in longer ones, and none in words with digits. Compared
with the trigrams of the first version, this finds the word that was meant for 81 % of made-up typos in words of four or five
letters instead of 74 %, and as many in longer words, two to four times as fast. It takes 242 MB instead of 181.

## The settings page

An owner can't know whether a title should count 5 or 6. They can see which of two results belongs at the top. So the page
shows the results of their own site next to the controls, and a control changes them while it is dragged.

- **The preview is the real search.** It runs the same code with other settings, filters of other plugins included, and
  compares the places with those that visitors get now. `Findings` collects what speaks for each post by field, and the
  settings page lists the fields that counted most first. On the 171,332 posts of trec-covid the server needs 11 ms for
  that in the median of nine searches, and up to 45 for very common words.
- **The browser ranks by itself while a slider moves.** Asking the server for each step showed 11 orders in a whole drag, and
  fewer when it is far away. So after each answer the page asks for the *evidence* too: the amounts that go into the formula,
  for all posts found if they are few, or else for the best ones as things are and with each weight at its highest and at 0
  (`FindContenders`). `ranking.js` puts them into the same formula as `Relevance`, 2 ms after a step. On trec-covid the
  evidence takes up to 35 KB and, in the median of 16 searches, 80 ms, but nobody waits for it.
- **The server has the last word.** It is asked again after each change, one question at a time and always about the latest
  settings, so an old answer never comes after a new one. Without the evidence, or when another plugin's filter changes the
  weights too, the page waits for the server.
- **Both rank alike,** which is tested. `tests/Searching/BrowserRankingTest.php` writes what the server says about many
  searches and weights to `tests/scripts/rankings.json`, and `ranking.test.js` compares the browser with it. That found a case
  where they differed: with fewer than 30 posts that have all the words, those with only some of them follow, and the browser
  didn't know these. Now `Breadth` says how far a search goes, and the preview says whether it has all posts (`has_all`).
- **The custom fields are shown with what is in them,** not as the names in the database. `ValueKind` tells texts and codes
  from numbers, dates and data that nobody searches for, `FieldNames` finds what people call a field, and each one says
  which search would find something with it. Private ones are marked, because everybody can search what is indexed.
- **Motion shows where something went,** and nothing else. Results slide to their new place on springs that can change course at
  any moment. What the keyboard does is there at once, and with less motion asked for, everything is.
- **What opens or closes really gets higher or lower,** a little in each frame (`Fold` in `motion.js`). Before, the page changed at
  once and then only looked as if things were still on their way, so texts lay over each other for a tenth of a second and
  buttons hung out of their cards. Moving the page itself costs a layout per frame, but no frame is lost by it. CSS can't do
  this alone yet: `interpolate-size` is missing in Firefox and Safari. A row that is closing is marked with `data-leaving`: it
  can't be used any more, is no part of the settings, and comes back from where it is when somebody undoes it.
- **Each control is the browser's own underneath:** the sliders are `input type="range"`, so keyboards, screen readers and touch
  work as everywhere. What only the eye gets from the moving results is also said: which result is first now, and how far each
  one moved. There are no shortcuts of a single letter (WCAG 2.1.4), and Ctrl+S, Ctrl+Z and Ctrl+Shift+Z do what they always do.
- **Nothing is saved by itself.** Visitors keep their results until the owner saves. Until then each change can be undone, and so
  can discarding all of them.
- **The page works on the index while it is open,** two seconds per request, and shows how far it is. So an index gets
  ready on a site where WP-Cron doesn't run.
- **It says what is true.** When too many posts failed, a new index is not used, and the page names them with the reason
  instead of showing progress that will never end.
- **Other requests don't pay for it.** The page is registered only in the admin, its routes don't read anything until one of
  them is called, and only `manage_options` gets an answer.
- **It is plain PHP, one stylesheet and a few small scripts,** without a build step or a framework. Each script does one thing,
  and they share only `window.fastSiteSearch`.

## Tests

- `tests/Language`, `tests/Indexing`, `tests/Searching`, `tests/Administration`: rules, without WordPress or a database.
- `tests/WordPress`: a real site. These compare results with WordPress's own, break the connection in the middle of a
  transaction, let two processes compete, change posts while an index is being made, and use the settings page's routes as
  each kind of user. CI runs them on MySQL 5.7 and 8.0 and MariaDB 10.11, on WordPress 6.5 and the latest, and on a network.
- `tests/scripts`: the ranking in the browser, with Node.js and nothing else.

## Free and paid

Decided 2026-12-28: this plugin is free and complete. wordpress.org does not allow locked features anyway.

A separate add-on, sold elsewhere as a low-priced yearly subscription, connects it to other plugins: WooCommerce, FacetWP and
more. The add-on uses only this plugin's public interface, which is its [filters and actions](../README.md#hooks). Whatever the
add-on needs from the core becomes a documented filter that anyone can use. As a built-in default so shops work out of the
box, core indexes `_sku`, weighs `meta:_sku` at 5, and lists the SKU slider when a `product` post type exists.

## Later

- **Phrase search** needs the positions of words, or a second look at the text of the posts that were found. Either may come
  later without harm: a new layout is a new generation, made while the old one goes on answering.
- **Clicks could tune the weights.** Visitors click the top results more whatever they are, so raw clicks mislead; propensity
  weighting corrects for that [5]. It needs much traffic.

## References

1. Järvelin, Kekäläinen. Cumulated gain-based evaluation of IR techniques. ACM TOIS 20(4), 2002. The collections: Thakur et
   al. BEIR. NeurIPS 2021, <https://github.com/beir-cellar/beir>.
2. Robertson, Zaragoza, Taylor. Simple BM25 extension to multiple weighted fields. CIKM 2004.
   <https://doi.org/10.1145/1031171.1031181>
3. Damerau. A technique for computer detection and correction of spelling errors. CACM 7(3), 1964.
   <https://doi.org/10.1145/363958.363994>. The 80 % figure is as later surveys cite it.
4. Bocek, Hunt, Stiller. Fast similarity search in large dictionaries. University of Zurich, 2007.
5. Joachims, Swaminathan, Schnabel. Unbiased learning-to-rank with biased feedback. WSDM 2017.
