# martj42 fixtures

Recorded rows of the `martj42/international_results` files (CC0-1.0) at commit
`ca84241bb3eed854a1956a2fab442fe4daad40dd` (`App\Content\Drafting\Datasets::SHAS`), used by
`tests/Unit/Catalogue/Martj42ReaderTest.php`. Untrusted data: only read as text, never executed.

- `former_names.csv` is the whole file, byte for byte.
- `results.csv`, `goalscorers.csv` and `shootouts.csv` are cut: rows were removed from the real files and each
  removed row is replaced by an empty line, so every kept row stays on its line number in the real file and a ref
  `#L<n>` made from the fixture equals the ref of the real file. The readers skip empty lines. The header is line 1.
- Kept rows are whole and unchanged:
  - `results.csv` (117 rows): every `FIFA World Cup` match of 1938, 1954 and 2022 (`2022-11-20` to `2022-12-18`), six
    `Friendly` matches of `2022-09-23` and `2022-09-27`, the CONIFA row `2014-06-01,Iraqi Kurdistan,Arameans Suryoye`
    (line 37780), the `2008-07-11` Viva World Cup row of the same sides (line 32139) and `1977-10-06,United States,China`
    with the quoted city "Washington, D.C." (line 11147);
  - `goalscorers.csv` (396 rows): every goal of those World Cup matches, matched on date, home and away team (172 for
    the 2022 World Cup); the friendlies have no goal rows in the real file either;
  - `shootouts.csv` (7 rows): the two first rows of the real file (empty `first_shooter`) and the five shootouts of the
    2022 World Cup.
- The real files have no Windows line endings and no byte order mark.
