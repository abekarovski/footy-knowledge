# openfootball fixtures

Recorded files of the openfootball repositories, used by the reader tests in `tests/Unit/Catalogue/Openfootball/`.
Untrusted data: they are only read as text, never executed.

Layout: `<repo>/<path>`, the repository folder name and the path of the file in the repository. Every file is stored
whole and byte for byte as `https://raw.githubusercontent.com/openfootball/<repo>/<sha>/<path>` serves it at the
commit pinned in `App\Content\Drafting\Datasets::SHAS`; the git blob id of each file equals the blob id in the
repository tree at that commit (`gh api repos/openfootball/<repo>/git/trees/<sha>?recursive=1`). All repositories are
CC0-1.0.

| Folder | Repository | Commit |
| --- | --- | --- |
| `football.json/` | openfootball/football.json | `e6744429ee395bc86f247348c6184bb08d4eb361` |
| `england/` | openfootball/england | `9ee7a0c351805c99cc334478a9bf04b7d0432fec` |
| `worldcup/` | openfootball/worldcup | `25260b1d629c74ade80b5724b0b7e21cd1104458` |
| `worldcup.json/` | openfootball/worldcup.json | `516d3825c3bd23fdc298c4014e84bde78f2d4965` |
| `euro/` | openfootball/euro | `88d150a6c8db43925ea327b87e990f653c999b11` |
| `champions-league/` | openfootball/champions-league | `abfaeddc2ee3d14f99ecc163c9ddb46cb4d67cef` |

Files: `football.json/2015-16/en.1.json` and `uefa.cl.json`; `england/archive/1990s/1992-93/1-premierleague.txt` and
`england/2009-10/1-premierleague.txt`; `worldcup.json/2022/` and `worldcup.json/1954/` with `worldcup.json` and
`worldcup-full.json`; `worldcup/more/2022_squads.txt` and `more/1954_squads.txt`; every Euro 1960 to 2024
`euro/<year>--<host>/euro.txt` and the Germany squads of 2021 and 2024; `champions-league/2020-21`, `2022-23` and
`2025-26` `cl.txt`.

Several of these files have Windows line endings (CRLF). The readers read both; a test pins that.
