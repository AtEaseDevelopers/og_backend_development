<?php

namespace App\Domains\MasterData\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A company's organisation chart (user, 14 Dec 2026), drawn on the page like a drawing board.
 *
 * data.nodes: what is on the chart, each with its place (x, y) -
 *   a POSITION: boxes side by side, each a title and a person: {id, type, x, y, boxes: [{title, name}]}
 *   a DEPARTMENT: a table: {id, type, x, y, title, groups: [{name, members: [{name, title}]}]}
 * data.links: the lines, from the bottom of one to the top of another: [{from, to}] - one line between two at most.
 *
 * Every box and every person row has its own id: a PLACE a user can be put in on the Add / Edit User form ("Organisation
 * chart position", user 15 Dec 2026). The active users of a place show there by themselves, so a new user appears and one
 * set inactive is gone without the chart being edited. A place with no user shows the name typed on the chart.
 */
class OrgChart extends Model
{
    public const POSITION = 'position';

    public const DEPARTMENT = 'department';

    protected $fillable = ['company_id', 'data', 'updated_by'];

    protected function casts(): array
    {
        return ['data' => 'array'];
    }

    /** What the page sent, kept to the shape above: texts cut to 120, places on the board, lines between real parts. */
    public static function clean(array $chart): array
    {
        $text = fn (mixed $value): string => mb_substr(trim(preg_replace('/\s+/u', ' ', is_scalar($value) ? (string) $value : '')), 0, 120);
        $place = fn (mixed $value): int => max(0, min(20000, (int) round((float) (is_numeric($value) ? $value : 0))));
        $nodes = [];
        // a place keeps the id it was sent with; one without (a chart saved before 15 Dec 2026, the default format) is
        // named after where it is, and no two places of a chart share one
        $taken = [];
        $slot = function (mixed $given, string $fallback) use (&$taken): string {
            $id = preg_replace('/[^A-Za-z0-9_-]/', '', is_scalar($given) ? (string) $given : '') ?: $fallback;
            while (isset($taken[$id])) {
                $id .= 'x';
            }
            $taken[$id] = true;

            return mb_substr($id, 0, 60);
        };

        foreach (array_slice(array_values((array) ($chart['nodes'] ?? [])), 0, 300) as $node) {
            $id = preg_replace('/[^A-Za-z0-9_-]/', '', is_scalar($node['id'] ?? null) ? (string) $node['id'] : '');

            if ($id === '' || isset($nodes[$id]) || ! is_array($node)) {
                continue;
            }

            $base = ['id' => $id, 'x' => $place($node['x'] ?? 0), 'y' => $place($node['y'] ?? 0)];

            if (($node['type'] ?? null) === self::DEPARTMENT) {
                $groups = [];
                foreach (array_slice(array_values((array) ($node['groups'] ?? [])), 0, 30) as $gi => $group) {
                    $members = [];
                    foreach (array_slice(array_values((array) ($group['members'] ?? [])), 0, 100) as $mi => $member) {
                        $members[] = ['id' => $slot($member['id'] ?? null, $id.'-g'.$gi.'m'.$mi), 'title' => $text($member['title'] ?? ''), 'name' => $text($member['name'] ?? '')];
                    }
                    $groups[] = ['name' => $text($group['name'] ?? ''), 'members' => $members];
                }
                $nodes[$id] = $base + ['type' => self::DEPARTMENT, 'title' => $text($node['title'] ?? ''), 'groups' => $groups];

                continue;
            }

            $boxes = [];
            foreach (array_slice(array_values((array) ($node['boxes'] ?? [])), 0, 12) as $bi => $box) {
                $boxes[] = ['id' => $slot($box['id'] ?? null, $id.'-b'.$bi), 'title' => $text($box['title'] ?? ''), 'name' => $text($box['name'] ?? '')];
            }
            $nodes[$id] = $base + ['type' => self::POSITION, 'boxes' => $boxes ?: [['id' => $slot(null, $id.'-b0'), 'title' => '', 'name' => '']]];
        }

        // one line between two parts at most, whichever way it was drawn; none to itself or to a part that is gone
        $links = [];
        foreach ((array) ($chart['links'] ?? []) as $link) {
            $from = is_scalar($link['from'] ?? null) ? (string) $link['from'] : '';
            $to = is_scalar($link['to'] ?? null) ? (string) $link['to'] : '';

            if ($from === $to || ! isset($nodes[$from], $nodes[$to]) || isset($links[$from.'>'.$to]) || isset($links[$to.'>'.$from])) {
                continue;
            }

            $links[$from.'>'.$to] = ['from' => $from, 'to' => $to];
        }

        return ['nodes' => array_values($nodes), 'links' => array_values($links)];
    }

    /** The format a company's chart starts from, shown until the company saves its own. */
    public static function defaultFormat(): array
    {
        $box = fn (string $id, int $x, int $y, string $title) => ['id' => $id, 'type' => self::POSITION, 'x' => $x, 'y' => $y, 'boxes' => [['title' => $title, 'name' => '']]];
        $group = fn (string $name, array $titles) => ['name' => $name, 'members' => array_map(fn (string $title) => ['name' => '', 'title' => $title], $titles)];
        $table = fn (string $id, int $x, int $y, string $title, array $groups) => ['id' => $id, 'type' => self::DEPARTMENT, 'x' => $x, 'y' => $y, 'title' => $title, 'groups' => $groups];

        // through clean(), so its boxes and rows get their place ids
        return self::clean([
            'nodes' => [
                $box('director', 470, 10, 'Director'),
                $box('advisor', 920, 10, 'Advisor'),
                $box('branch', 100, 110, 'Branch Manager'),
                $box('logistics', 470, 110, 'Logistics Manager'),
                $box('finance', 800, 110, 'Finance, Admin & HR Manager'),
                $table('d-warehouse', 50, 220, 'Warehouse Department', [$group('', ['Store Supervisor', 'Storekeeper'])]),
                $table('d-logistics', 400, 220, 'Logistics Department', [$group('Logistics Coordination', ['Logistics Executive']), $group('Logistics Operation', ['Admin Executive', 'Clerk'])]),
                $table('d-accounts', 770, 220, 'Accounts & HR Department', [$group('Accounts', ['Accounts Executive']), $group('Credit Control', ['Credit Control Executive'])]),
            ],
            'links' => [
                ['from' => 'director', 'to' => 'branch'], ['from' => 'director', 'to' => 'logistics'], ['from' => 'director', 'to' => 'finance'],
                ['from' => 'branch', 'to' => 'd-warehouse'], ['from' => 'logistics', 'to' => 'd-logistics'], ['from' => 'finance', 'to' => 'd-accounts'],
            ],
        ]);
    }

    /** A company's chart: its own, else the default format. */
    public static function forCompany(?int $companyId): array
    {
        $own = $companyId ? self::query()->where('company_id', $companyId)->first() : null;

        return ($own ? self::clean($own->data ?? []) : self::defaultFormat()) + ['default' => $own === null];
    }

    /**
     * "Organisation chart position" on the user form: every place of the charts of the companies given, by company -
     * [company => ["companyId:placeId" => "Warehouse Department · Storekeeper"]]. The value is users.org_chart_position.
     */
    public static function positionOptions(iterable $companies): array
    {
        $options = [];
        $label = fn (string ...$parts): string => implode(' · ', array_filter($parts, fn (string $p) => $p !== '')) ?: 'No title';

        foreach ($companies as $company) {
            foreach (self::forCompany($company->id)['nodes'] as $node) {
                foreach ($node['boxes'] ?? [] as $box) {
                    $options[$company->name][$company->id.':'.$box['id']] = $label($box['title']);
                }
                foreach ($node['groups'] ?? [] as $group) {
                    foreach ($group['members'] as $member) {
                        $options[$company->name][$company->id.':'.$member['id']] = $label($node['title'], $group['name'], $member['title']);
                    }
                }
            }
        }

        return $options;
    }

    /** The active users put in each place of a company's chart: [placeId => [names]]. */
    public static function staffOf(?int $companyId): array
    {
        $staff = [];
        $users = \App\Models\User::query()->where('is_active', true)->where('org_chart_position', 'like', ((int) $companyId).':%')->orderBy('name')->get(['name', 'org_chart_position']);

        foreach ($users as $user) {
            $staff[explode(':', $user->org_chart_position, 2)[1]][] = $user->name;
        }

        return $staff;
    }
}
