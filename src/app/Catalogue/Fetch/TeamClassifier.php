<?php

namespace App\Catalogue\Fetch;

use App\Content\Drafting\WikidataItems;
use App\Enums\TeamGender;

/**
 * Sorts the teams of footballers' P54 (member of sports team) by their direct P31 (instance of) classes, any
 * non-deprecated statement, in this order: a QID on EXCLUDED_TEAMS or a class in EXCLUDED_CLASSES is excluded, a
 * class in NATIONAL_CLASSES makes a national team (nations and FIFA codes; a spell and a national_teams.jsonl row only
 * when genderOf() names a senior team), a class in CLUB_CLASSES a
 * club, and so does a team whose classes are all GENERIC_CLASSES when its P641 (sport) holds a FOOTBALL sport
 * (Boca Juniors and San Lorenzo are only "sports club"); anything else is unknown, skipped and counted in
 * catalogue:fetch's P31 histogram so the tables grow in review. Every class and team was checked on Wikidata on
 * 2026-11-29.
 */
final class TeamClassifier
{
    public const string CLUB = 'club';

    public const string NATIONAL = 'national';

    public const string EXCLUDED = 'excluded';

    public const string UNKNOWN = 'unknown';

    public const string INSTANCE_OF = 'P31';

    public const string COUNTRY = 'P17';

    public const string COUNTRY_FOR_SPORT = 'P1532';

    public const string SPORT = 'P641';

    /** competition class (P2094): "men's association football" or "women's association football" for a senior team. */
    public const string COMPETITION_CLASS = 'P2094';

    /** part of (P361) and parent organization (P749): the club a first-team item belongs to. */
    public const string PART_OF = 'P361';

    public const string PARENT_ORGANIZATION = 'P749';

    /** men's association football team: the class of a club's first-team item (Q97905919, "first men's soccer team of FC Bayern München"). */
    public const string FIRST_TEAM_CLASS = 'Q103229495';

    /** multi-sports club: a club of several sports, whose football club is a separate item. */
    public const string MULTI_SPORTS_CLASS = 'Q13580678';

    /** women's association football team and women's association football club: a women's section. */
    public const array WOMEN_CLASSES = [
        'Q28140340' => "women's association football team",
        'Q51481377' => "women's association football club",
    ];

    /**
     * The P2094 values of a senior national team, checked on Wikidata on 2026-12-01: Germany (Q43310) and Argentina
     * (Q79800) have Q31930761, Germany women (Q154408) Q606060; Italy under-21 (Q922698) and Portugal under-21
     * (Q1630430) have Q44417630 "men's U21 association football". 250 teams with P31 Q135408445, Q31930761 and a
     * P3441, 215 teams with P31 Q23905105, Q606060 and a P3441.
     */
    public const array SENIOR_COMPETITION_CLASSES = [
        'Q31930761' => TeamGender::Men,
        'Q606060' => TeamGender::Women,
    ];

    /**
     * Senior national teams whose item has no P2094 (the skipped-team report of the 2026-12-02 fetch lists them), by
     * their English labels "Guam men's national football team" and "Somalia women's national football team", reviewed
     * on 2026-12-02: no age group, no Olympic or disability team. Only an item without any P2094 statement is read
     * from here.
     */
    public const array SENIOR_WITHOUT_COMPETITION_CLASS = [
        'Q270203' => TeamGender::Men,
        'Q136684236' => TeamGender::Women,
    ];

    /** Clubs, men's and women's. */
    public const array CLUB_CLASSES = [
        'Q476028' => 'association football club',
        'Q103229495' => "men's association football team",
        'Q103231176' => "men's association football club",
        'Q28140340' => "women's association football team",
        'Q51481377' => "women's association football club",
        'Q94579592' => 'defunct association football club',
        'Q14752149' => 'amateur football club',
    ];

    /**
     * Classes that say nothing about the sport. Checked on 2026-11-29 among the teams catalogue:fetch could not
     * classify: of the 90 teams whose only class is sports club, 85 have P641 association football; those without
     * it (Legia Warsaw's multi-sport item, IK Skovbakken, Le Havre AC) stay unknown, and so do football clubs whose
     * P641 is futsal (Pescara Calcio a 5).
     */
    public const array GENERIC_CLASSES = [
        'Q847017' => 'sports club',
        'Q13580678' => 'multi-sports club',
        'Q15944511' => 'association football team',
        'Q12973014' => 'sports team',
        'Q17270000' => 'football club', // of any football code: association, rugby, American, Australian rules
        'Q20639856' => 'professional sports team',
        'Q163740' => 'nonprofit organization',
    ];

    /** The P641 values that make a team of GENERIC_CLASSES a club. */
    public const array FOOTBALL = [
        'Q2736' => 'association football',
        'Q31930761' => "men's association football",
        'Q606060' => "women's association football",
    ];

    /**
     * First-team items of a club that carry neither P361 nor P749, by QID, with the club item they stand for. Checked on
     * Wikidata on 2026-12-02: each item's P31 is Q103229495, its description is "first men's team of <the club>", and
     * the club item has the same English label and country (Q183). FC Augsburg's club and first team both have P118
     * (league) Bundesliga Q82595; 1. FC Union Berlin's club and first team both have P527 (has part) Q135403565.
     */
    public const array FIRST_TEAMS = [
        'Q97905916' => 'Q15755', // FC Augsburg, "first men's team of FC Augsburg" -> FC Augsburg
        'Q97927360' => 'Q141971', // 1. FC Union Berlin, "first men's team of 1. FC Union Berlin" -> 1. FC Union Berlin
    ];

    /**
     * Multi-sports clubs whose association football club is a separate item: a P54 at the multi-sports club is a
     * spell at its football club, also when the multi-sports club lacks a P641. Checked on 2026-11-29 for the
     * multi-sports clubs of footballers' spells whose football club is a catalogue club (P527 has part, or the same
     * name, place and founding date).
     */
    public const array SECTIONS = [
        'Q141882' => 'Q97927365', // FC Erzgebirge Aue (sports club) -> FC Erzgebirge Aue, "first men's team of FC Erzgebirge Aue"
        'Q267574' => 'Q11492669', // Aalborg Boldspilklub -> AaB Fodbold (P527)
        'Q279818' => 'Q24074158', // KS Cracovia -> Cracovia (P527)
        'Q597992' => 'Q18334983', // Västra Frölunda IF -> Västra Frölunda IF Fotboll (P527)
        'Q621824' => 'Q122981749', // East Bengal Club (P641 team sport) -> East Bengal FC, its football club in Kolkata
        'Q638288' => 'Q7482049', // Strømsgodset IF -> Strømsgodset TF (both founded 1907-02-10 in Drammen)
        'Q750031' => 'Q112246142', // IK Skovbakken (P641 handball, basketball) -> IK Skovbakken, association football team (P527)
        'Q1812607' => 'Q193749', // Legia Warsaw (sports club, no P641) -> Legia Warsaw, association football club (P527)
        'Q2819143' => 'Q201584', // A.E.K. -> AEK Athens F.C. (both founded 1924-04-13 in Nea Filadelfeia)
        'Q13416768' => 'Q592241', // G.S. Iraklis Thessalonikis -> its men's association football item (both 1908-11-29)
        'Q16737833' => 'Q1277456', // Panachaiki G.E. -> Panachaiki F.C. (both in Patras)
        'Q58414784' => 'Q597715', // Valur -> Valur, "football division of Valur sports club" (P527)
        'Q58436702' => 'Q279886', // Stjarnan (sports club) -> Stjarnan, association football club (P527)
    ];

    /**
     * Senior national teams. Youth national teams with only Q6979593 or Q135408445 (e.g. Portugal under-21,
     * Q1630430; Italy under-21, Q922698) land here too: they never give a spell and name the same country.
     */
    public const array NATIONAL_CLASSES = [
        'Q6979593' => 'national association football team',
        'Q135408445' => "men's national association football team",
        'Q23905105' => "women's national association football team",
    ];

    /** Youth, Olympic, B, reserve, academy, college and other non-senior teams. */
    public const array EXCLUDED_CLASSES = [
        'Q2412834' => 'reserve team',
        'Q134468886' => 'association football academy',
        'Q31532' => 'farm team',
        'Q131453774' => 'under-19 football team',
        'Q21945604' => 'national youth football team',
        'Q23904673' => 'national under-15 association football team',
        'Q23904672' => 'national under-16 association football team',
        'Q23901123' => 'national under-17 association football team',
        'Q67608976' => "women's national under-17 association football team",
        'Q23904671' => 'national under-18 association football team',
        'Q23901137' => 'national under-19 association football team',
        'Q23895910' => 'national under-20 association football team',
        'Q6979740' => 'national under-21 association football team',
        'Q23847779' => 'national under-23 association football team',
        'Q1203196' => 'Germany national youth association football team',
        'Q5552186' => "Germany women's national youth association football team",
        'Q5401510' => 'Estonia national youth football team',
        'Q23759293' => 'national Olympic football team',
        'Q45053817' => 'secondary national association football team',
        'Q45045176' => 'national amateur association football team',
        'Q45043950' => 'military national association football team',
        'Q47460286' => 'national beach soccer team',
        'Q94696559' => 'national futsal team',
        'Q16632355' => 'futsal club',
        'Q18558301' => 'college sports team',
    ];

    /**
     * Reserve, B, C, under-21/23, youth, academy, university and representative (league XI) teams whose P31 holds
     * only club or generic classes, by their English label.
     * Reviewed: each was found among the clubs of catalogue:fetch on 2026-11-29 by its name (B, II, -2, U-23,
     * Youth, Juvenil, Reserves, Academy...) and its label and description checked on Wikidata the same day. Teams
     * whose name only looks like one are not on it: Akademisk Boldklub, Willem II, Puskás Akadémia, Akademiya
     * Tolyatti (senior clubs); Feyenoord Academy Ghana, Kadji Sports Academy, FC Juniors OÖ, SD Juvenil and AFC Ajax
     * Amateurs (described only as clubs).
     */
    public const array EXCLUDED_TEAMS = [
        'Q32537' => 'RCD Espanyol B',
        'Q107421' => 'VfB Stuttgart II',
        'Q595205' => 'Europe XI', // representative team
        'Q636709' => 'Red Bull Bragantino II',
        'Q739468' => 'Chicago Fire U-23',
        'Q780539' => 'Atlético Madrid B',
        'Q791554' => 'Bayern Munich Junior Team',
        'Q794970' => 'Athletic Bilbao B',
        'Q865720' => 'Borussia Dortmund II',
        'Q914169' => 'RCD Mallorca B',
        'Q918044' => 'Valencia CF Mestalla',
        'Q920604' => 'C.D. Guadalajara Reserves and Academy',
        'Q950835' => 'Sevilla Atlético',
        'Q1067750' => 'Real Sociedad B',
        'Q1094113' => 'Villarreal CF B',
        'Q1705764' => 'Deportivo Fabril',
        'Q1908962' => 'Rayo Vallecano B',
        'Q2034786' => 'FC Sevastopol-2',
        'Q2038093' => 'FC Shakhtar-2 Donetsk',
        'Q2040625' => 'FC Metalurh-2 Zaporizhzhia',
        'Q2346842' => 'FC Barcelona C',
        'Q2349507' => 'Getafe CF B',
        'Q2391728' => 'FC Rubin-2 Kazan',
        'Q2569964' => 'UD Almería B',
        'Q2657829' => 'Osasuna B',
        'Q2698432' => 'Real Betis B',
        'Q2975407' => 'Atlético Madrid C',
        'Q2982210' => 'Sporting de Gijón B',
        'Q3321644' => 'Villarreal CF C',
        'Q3395169' => 'Juventus F.C. Youth Sector',
        'Q3441620' => 'FC Dinamo București II',
        'Q3494112' => 'Sporting CP B',
        'Q3664500' => 'Orlando City U-23',
        'Q3736767' => 'FC Schalke 04 II',
        'Q4107588' => 'SV Werder Bremen II',
        'Q4191365' => 'FC Zenit-2',
        'Q4545849' => '1. FC Nürnberg II',
        'Q4708966' => 'Albacete Balompié B',
        'Q5006215' => 'C.S. Marítimo B',
        'Q5010143' => 'CD Tenerife B',
        'Q5202316' => 'Cádiz CF B',
        'Q5260721' => 'Deportivo Alavés B',
        'Q5423714' => 'FC Porto B',
        'Q5424829' => 'FC Augsburg II',
        'Q5424977' => 'FC Ingolstadt 04 II',
        'Q5513963' => 'GNK Dinamo Zagreb Academy',
        'Q5644342' => 'Hamburger SV II',
        'Q6101985' => 'Real Madrid Juvenil', // P31: association football club
        'Q6509059' => 'League of Ireland XI', // representative team
        'Q6518070' => 'Legia Warsaw II',
        'Q7118408' => 'Terengganu F.C. II',
        'Q7301102' => 'Real Valladolid B',
        'Q7387221' => 'S.L. Benfica B',
        'Q7395129' => 'SV Wehen Wiesbaden II',
        'Q7403333' => 'Harimau Muda C',
        'Q7437735' => 'Scottish Football League XI', // representative team
        'Q7551930' => 'Sociedade Esportiva Palmeiras B',
        'Q7572134' => 'SpVgg Greuther Fürth II',
        'Q7579547' => 'Sporting C.P. Youth and Academy', // P31: association football club
        'Q7671747' => 'TSV 1860 München II',
        'Q7924284' => 'VfL Bochum II',
        'Q9006245' => 'Hércules CF B',
        'Q9177989' => 'FC Borysfen-2 Boryspil',
        'Q9196665' => 'CD Leganés B',
        'Q9212539' => 'Harimau Muda B',
        'Q11697260' => 'Pachuca Reserves',
        'Q12882770' => 'Panathinaikos F.C. Academy',
        'Q14118284' => 'Eintracht Frankfurt II',
        'Q15384017' => 'FC Krasnodar-2',
        'Q15972883' => '1. FC Köln II',
        'Q16525407' => '1. FC Kaiserslautern II',
        'Q16525419' => '1. FSV Mainz 05 II',
        'Q16536906' => 'Bayer 04 Leverkusen II',
        'Q16559523' => 'Eintracht Braunschweig II',
        'Q16573990' => 'Hannover 96 II',
        'Q16637410' => 'TSG 1899 Hoffenheim II',
        'Q16645947' => 'VfL Wolfsburg II',
        'Q16852137' => 'The Football League XI', // representative team
        'Q17189914' => 'J.League U-22 Selection',
        'Q17209538' => 'Kwansei Gakuin University Soccer Club',
        'Q17521353' => 'Arminia Bielefeld II', // P31 men's association football team, P361 Arminia Bielefeld; the label says reserve
        'Q18127493' => 'SSV Jahn Regensburg II', // same
        'Q18343817' => 'Portland Timbers 2', // reserve team of Portland Timbers
        'Q18378129' => 'Tacoma Defiance', // reserve squad of Seattle Sounders FC
        'Q18704184' => 'Karlsruher SC II',
        'Q18913672' => 'Red Bull New York II',
        'Q20568369' => 'FSV Frankfurt II',
        'Q20631356' => 'SC Freiburg II',
        'Q20921799' => 'Atlético Madrid Juvenil',
        'Q20978061' => 'Villarreal CF Youth',
        'Q20994272' => 'RB Leipzig II',
        'Q21070839' => 'Philadelphia Union II',
        'Q22936201' => 'S.S.C. Napoli Youth Sector',
        'Q23210523' => 'Watford F.C. Under-23s',
        'Q24185264' => 'Gamba Osaka U-23',
        'Q26944827' => 'FC St. Pauli II',
        'Q26955857' => 'Fortuna Düsseldorf II',
        'Q28065693' => 'Hansa Rostock II', // same
        'Q28129709' => 'FC Tokyo U-23',
        'Q28404864' => 'CA Osasuna Juvenil',
        'Q28450940' => 'RCD Espanyol Youth',
        'Q28452980' => 'FC Barcelona B', // the women's B team; P31: women's association football team
        'Q30115818' => 'UD Salamanca B',
        'Q39045328' => 'FC Krylia Sovetov-2 Samara',
        'Q48862992' => 'Galatasaray U21',
        'Q51804971' => 'Energie Cottbus II', // same
        'Q55614755' => 'JFA Academy Fukushima LSC',
        'Q55632216' => 'SK Slavia Prague B',
        'Q60761240' => 'North Texas SC', // reserve team of FC Dallas
        'Q65090007' => 'Sigma FC', // youth development academy
        'Q98228613' => 'SK Rapid Wien II',
        'Q104841323' => 'CD Logroñés B',
        'Q107410262' => 'Olympiacos B',
        'Q108642811' => 'Zaragoza CFF B',
        'Q108748326' => 'FC Bayern Munich II (Women)', // P31: association football club
    ];

    /** @param  array<string, mixed>  $entity */
    public static function classify(string $qid, array $entity): string
    {
        $classes = array_flip(self::classes($entity));

        return match (true) {
            isset(self::EXCLUDED_TEAMS[$qid]), array_intersect_key($classes, self::EXCLUDED_CLASSES) !== [] => self::EXCLUDED,
            array_intersect_key($classes, self::NATIONAL_CLASSES) !== [] => self::NATIONAL,
            array_intersect_key($classes, self::CLUB_CLASSES) !== [] => self::CLUB,
            $classes !== [] && array_diff_key($classes, self::GENERIC_CLASSES) === [] && self::playsFootball($entity) => self::CLUB,
            default => self::UNKNOWN,
        };
    }

    /**
     * Whether the item is a club's first-team item: P31 holds FIRST_TEAM_CLASS and no women's class. A club that is
     * also a men's team (Manchester United, AC Milan) is one too; whether it stands for another club is
     * parentLinks()'s question.
     *
     * @param  array<string, mixed>  $entity
     */
    public static function isFirstTeam(array $entity): bool
    {
        $classes = array_flip(self::classes($entity));

        return isset($classes[self::FIRST_TEAM_CLASS]) && array_intersect_key($classes, self::WOMEN_CLASSES) === [];
    }

    /**
     * The items a first-team item is part of (P361) or has as parent organization (P749), non-deprecated, each once,
     * in statement order; for an item with neither, the club FIRST_TEAMS names. Empty for an item that is no first team
     * (a women's section, a club that is part of a multi-sports club).
     *
     * @param  array<string, mixed>  $entity
     * @return list<string>
     */
    public static function parentLinks(array $entity): array
    {
        if (! self::isFirstTeam($entity) || self::classify(is_string($entity['id'] ?? null) ? $entity['id'] : '', $entity) === self::EXCLUDED) {
            return [];
        }
        $parents = [];
        foreach ([self::PART_OF, self::PARENT_ORGANIZATION] as $property) {
            foreach (WikidataItems::statements($entity, $property) as $statement) {
                if (($qid = WikidataItems::item($statement)) !== null) {
                    $parents[] = $qid;
                }
            }
        }
        $parents = array_values(array_unique($parents));
        $reviewed = self::FIRST_TEAMS[is_string($entity['id'] ?? null) ? $entity['id'] : ''] ?? null;

        return $parents === [] && $reviewed !== null ? [$reviewed] : $parents;
    }

    /**
     * Whether an item can be the club a first team stands for: a club (classify()) that is no multi-sports club
     * (APOEL Nicosia has nine sports, APOEL F.C. is its football club) and no women's team or club. A sports club that
     * plays association football (SC Eltersdorf, 1. FC Schweinfurt 05) is one.
     *
     * @param  array<string, mixed>  $entity
     */
    public static function isParentClub(string $qid, array $entity): bool
    {
        $classes = array_flip(self::classes($entity));

        return self::classify($qid, $entity) === self::CLUB
            && ! isset($classes[self::MULTI_SPORTS_CLASS])
            && array_intersect_key($classes, self::WOMEN_CLASSES) === [];
    }

    /**
     * Whether a non-deprecated P641 (sport) statement of the item names association football.
     *
     * @param  array<string, mixed>  $entity
     */
    public static function playsFootball(array $entity): bool
    {
        foreach (WikidataItems::statements($entity, self::SPORT) as $statement) {
            if (isset(self::FOOTBALL[WikidataItems::item($statement) ?? ''])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The gender of a senior national team: the item is a NATIONAL_CLASSES team and every non-deprecated P2094 value is
     * "men's association football" (men) or every one is "women's association football" (women). Youth teams, which
     * share the P31 classes, have another P2094 (or none) and are no senior team: null, as for a team that is none of
     * these, one with no P2094 and one with a men's and a women's value.
     *
     * @param  array<string, mixed>  $entity
     */
    public static function genderOf(array $entity): ?TeamGender
    {
        if (array_intersect_key(array_flip(self::classes($entity)), self::NATIONAL_CLASSES) === []) {
            return null;
        }
        $genders = [];
        $statements = WikidataItems::statements($entity, self::COMPETITION_CLASS);
        if ($statements === [] && is_string($entity['id'] ?? null) && isset(self::SENIOR_WITHOUT_COMPETITION_CLASS[$entity['id']])) {
            return self::SENIOR_WITHOUT_COMPETITION_CLASS[$entity['id']];
        }
        foreach ($statements as $statement) {
            $class = WikidataItems::item($statement);
            $gender = self::SENIOR_COMPETITION_CLASSES[$class ?? ''] ?? null;
            if ($gender === null) {
                return null;
            }
            $genders[$gender->value] = $gender;
        }

        return count($genders) === 1 ? array_values($genders)[0] : null;
    }

    /**
     * The item's direct P31 classes, without deprecated statements, in statement order.
     *
     * @param  array<string, mixed>  $entity
     * @return list<string>
     */
    public static function classes(array $entity): array
    {
        $classes = [];
        foreach (WikidataItems::statements($entity, self::INSTANCE_OF) as $statement) {
            if (($class = WikidataItems::item($statement)) !== null) {
                $classes[] = $class;
            }
        }

        return array_values(array_unique($classes));
    }

    /**
     * The country a national team plays for: its single best P1532 (country for sport), else the single P1532
     * qualifier on its P31 statements, else its single best P17 (country). England's P17 is the United Kingdom,
     * its P1532 England. The QID as the statement holds it: CatalogueFetcher follows a redirect to its target.
     *
     * @param  array<string, mixed>  $team
     */
    public static function nationOf(array $team): ?string
    {
        $sport = self::items(WikidataItems::best($team, self::COUNTRY_FOR_SPORT));
        if (count($sport) === 1) {
            return $sport[0];
        }

        $qualified = [];
        foreach (WikidataItems::statements($team, self::INSTANCE_OF) as $statement) {
            foreach ((array) ($statement['qualifiers'][self::COUNTRY_FOR_SPORT] ?? []) as $snak) {
                if (is_array($snak) && ($qid = WikidataItems::item($snak)) !== null) {
                    $qualified[$qid] = true;
                }
            }
        }
        if (count($qualified) === 1) {
            return array_key_first($qualified);
        }

        $country = self::items(WikidataItems::best($team, self::COUNTRY));

        return count($country) === 1 ? $country[0] : null;
    }

    /**
     * @param  list<array<string, mixed>>  $statements
     * @return list<string>
     */
    private static function items(array $statements): array
    {
        $items = [];
        foreach ($statements as $statement) {
            if (($qid = WikidataItems::item($statement)) !== null) {
                $items[] = $qid;
            }
        }

        return array_values(array_unique($items));
    }
}
