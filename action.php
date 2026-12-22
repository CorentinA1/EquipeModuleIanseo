<?php
/**
 * action.php — points d'entrée JSON de l'assistant et du tableau de bord (?act=…).
 *
 * Paramètres communs : mode (classe|libre|epreuve), divs[], classes[], settings {size_min, size_max, armes},
 * ev (code de l'épreuve, mode epreuve).
 * Lecture  : init, load (archers listés et composition actuelle), propose, preview, log
 * Écriture : apply, undo, delete — jeton de session, droit Participants en écriture ;
 *            modes classe et epreuve : participants non verrouillés.
 */
$JSON = ['error' => 1, 'msg' => 'Accès refusé.'];
require_once dirname(__FILE__, 4) . '/config.php';
if (!CheckTourSession() || !hasFullACL(AclParticipants, 'pEntries', AclReadOnly)) JsonOut($JSON);

require_once __DIR__ . '/lib.php';

$in = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($in)) $in = [];
$in += $_REQUEST;
$act = (string) ($in['act'] ?? '');
$mode = in_array($in['mode'] ?? '', ['libre', 'epreuve'], true) ? $in['mode'] : 'classe';
$ev = (string) ($in['ev'] ?? '');
$armes = Equipe_settings($in['settings'] ?? [])['armes'];
$divs = array_map('strval', (array) ($in['divs'] ?? []));
$cls = array_map('strval', (array) ($in['classes'] ?? []));

$canWrite = hasFullACL(AclParticipants, 'pEntries', AclReadWrite);

/** Refuse une écriture si une condition de sécurité manque. */
function Equipe_require_write($mode)
{
    global $canWrite, $in;
    $fail = function ($msg) { JsonOut(['error' => 1, 'msg' => $msg]); };
    if (empty($_SESSION['EQUIPE_TOKEN']) || !hash_equals($_SESSION['EQUIPE_TOKEN'], (string) ($in['token'] ?? ''))) $fail('Jeton de sécurité invalide : rechargez la page.');
    if (!$canWrite) $fail('Droit « Participants » en écriture nécessaire.');
    if ($mode !== 'libre' && IsBlocked(BIT_BLOCK_PARTICIPANT)) $fail('La liste des participants est verrouillée.');
}

switch ($act) {

    case 'init':
        $state = Equipe_state();
        $classes = [];
        foreach (Equipe_classes() as $id => $c) $classes[] = ['id' => $id, 'name' => $c['name'], 'sex' => $c['sex']];
        $divisions = [];
        foreach (Equipe_divisions() as $id => $name) $divisions[] = ['id' => $id, 'name' => $name];
        // Nombre d'archers par catégorie, pour guider le choix des critères.
        $counts = [];
        $entries = Equipe_entries();
        foreach ($entries as $e) if ($e['counted']) $counts[Equipe_cat($e)] = ($counts[Equipe_cat($e)] ?? 0) + 1;
        $events = [];
        foreach (Equipe_events() as $c => $x) {
            $events[] = ['code' => $c, 'name' => $x['name'], 'mixed' => $x['mixed'], 'need' => Equipe_ev_need_label($x), 'engaged' => $x['engaged'],
                'archers' => array_sum(array_map('count', Equipe_ev_section($x, $entries)['clubs'])), 'teams' => count(Equipe_ev_current($x, $entries))];
        }
        // Contrôles des inscriptions multiples et annulation : pages Contrôles et tableau de bord.
        $JSON = [
            'error' => 0,
            'state' => $state,
            'canWrite' => $canWrite,
            'divisions' => $divisions,
            'classes' => $classes,
            'counts' => $counts,
            'events' => $events,
        ];
        break;

    // Archers listés par section et par club, et composition actuelle.
    case 'load':
        $entries = Equipe_entries();
        $countries = Equipe_countries();
        $event = $mode === 'epreuve' ? (Equipe_events()[$ev] ?? null) : null;
        if ($mode === 'epreuve' && !$event) JsonOut(['error' => 1, 'msg' => 'Épreuve par équipes introuvable.']);
        $eligible = $event ? Equipe_ev_eligible($event, Equipe_ev_fields()) : [];
        $sections = $event ? [$ev => Equipe_ev_section($event, $entries) + ['classes' => [], 'known' => true, 'sub' => '']]
            : Equipe_sections($mode, $divs, $cls, $entries, $armes);
        $native = $mode === 'classe' ? Equipe_native_teams(array_keys($sections)) : [];
        $out = [];
        foreach ($sections as $key => $s) {
            $clubs = [];
            foreach ($s['clubs'] as $club => $ids) {
                $clubs[] = [
                    'id' => $club, 'code' => $countries[$club]['code'] ?? '', 'name' => $countries[$club]['name'] ?? '?',
                    'native' => isset($native[$key][$club]) ? ['score' => $native[$key][$club]['score'], 'rank' => $native[$key][$club]['rank']] : null,
                    'archers' => array_map(function ($id) use ($entries, $eligible) {
                        $e = $entries[$id];
                        return ['id' => $id, 'name' => Equipe_person($e), 'div' => $e['div'], 'cls' => $e['cls'], 'g' => $eligible[$id]['g'] ?? 0, 'sex' => $e['sex'], 'score' => $e['score']];
                    }, $ids),
                ];
            }
            usort($clubs, function ($a, $b) { return strnatcasecmp($a['name'], $b['name']); });
            $out[] = ['key' => $key, 'title' => $mode !== 'libre' ? $key . ' — ' . $s['label'] : $s['label'],
                'need' => $event['need'] ?? null, 'labels' => $event['labels'] ?? null, 'partial' => $event['partial'] ?? false, 'engaged' => $event['engaged'] ?? false,
                'sub' => $event ? Equipe_ev_need_label($event) : ($mode === 'classe' ? $s['sub'] : 'Classes : ' . implode(', ', $s['classes'])), 'known' => $s['known'], 'clubs' => $clubs];
        }
        $JSON = ['error' => 0, 'mode' => $mode, 'sections' => $out, 'teams' => $event ? Equipe_ev_current($event, $entries) : Equipe_current($mode, $sections, $entries)];
        break;

    case 'propose':
        if ($mode === 'epreuve') {
            $event = Equipe_events()[$ev] ?? null;
            $JSON = $event ? ['error' => 0, 'teams' => Equipe_ev_propose($event, Equipe_entries())] : ['error' => 1, 'msg' => 'Épreuve par équipes introuvable.'];
            break;
        }
        $JSON = ['error' => 0, 'teams' => Equipe_propose($mode, $divs, $cls, $in['settings'] ?? [])];
        break;

    case 'preview':
        $plan = $mode === 'epreuve' ? Equipe_ev_plan($ev, $in['teams'] ?? []) : Equipe_plan($mode, $divs, $cls, $in['teams'] ?? [], $in['settings'] ?? []);
        unset($plan['teams']);
        $JSON = ['error' => 0, 'plan' => $plan];
        break;

    case 'apply':
        Equipe_require_write($mode);
        $r = $mode === 'epreuve' ? Equipe_ev_apply($ev, $in['teams'] ?? [], (string) ($in['plan'] ?? ''), !empty($in['confirm']))
            : Equipe_apply($mode, $divs, $cls, $in['teams'] ?? [], $in['settings'] ?? [], (string) ($in['plan'] ?? ''), !empty($in['confirm']));
        if (isset($r['plan'])) unset($r['plan']['teams']);
        $JSON = ['error' => $r['ok'] ? 0 : 1, 'msg' => $r['msg'], 'plan' => $r['plan'] ?? null];
        break;

    case 'undo':
        $u = Equipe_undo_info();
        Equipe_require_write($u['mode'] ?? 'classe');
        $r = Equipe_undo(!empty($in['confirm']));
        $JSON = ['error' => $r['ok'] ? 0 : 1, 'msg' => $r['msg']];
        break;

    // Suppression depuis le tableau de bord.
    case 'delete':
        $kind = ($in['kind'] ?? '') === 'classe' ? 'classe' : 'libre';
        Equipe_require_write($kind);
        if ($kind === 'classe') {
            $r = Equipe_delete_class((string) ($in['cat'] ?? ''), intval($in['club'] ?? 0), !empty($in['confirm']));
        } else {
            $r = Equipe_delete_free(!empty($in['all']) ? null : [['club' => intval($in['club'] ?? 0), 'members' => (array) ($in['members'] ?? [])]]);
        }
        $JSON = ['error' => $r['ok'] ? 0 : 1, 'msg' => $r['msg']];
        break;

    case 'log':
        $JSON = ['error' => 0, 'log' => array_slice(Equipe_log_read(), 0, 100)];
        break;

    default:
        $JSON['msg'] = 'Action inconnue.';
}
JsonOut($JSON);
