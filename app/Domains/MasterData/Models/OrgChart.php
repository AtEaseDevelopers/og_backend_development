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

        foreach (array_slice(array_values((array) ($chart['nodes'] ?? [])), 0, 300) as $node) {
            $id = preg_replace('/[^A-Za-z0-9_-]/', '', is_scalar($node['id'] ?? null) ? (string) $node['id'] : '');

            if ($id === '' || isset($nodes[$id]) || ! is_array($node)) {
                continue;
            }

            $base = ['id' => $id, 'x' => $place($node['x'] ?? 0), 'y' => $place($node['y'] ?? 0)];

            if (($node['type'] ?? null) === self::DEPARTMENT) {
                $groups = [];
                foreach (array_slice(array_values((array) ($node['groups'] ?? [])), 0, 30) as $group) {
                    $members = [];
                    foreach (array_slice(array_values((array) ($group['members'] ?? [])), 0, 100) as $member) {
                        $members[] = ['name' => $text($member['name'] ?? ''), 'title' => $text($member['title'] ?? '')];
                    }
                    $groups[] = ['name' => $text($group['name'] ?? ''), 'members' => $members];
                }
                $nodes[$id] = $base + ['type' => self::DEPARTMENT, 'title' => $text($node['title'] ?? ''), 'groups' => $groups];

                continue;
            }

            $boxes = [];
            foreach (array_slice(array_values((array) ($node['boxes'] ?? [])), 0, 12) as $box) {
                $boxes[] = ['title' => $text($box['title'] ?? ''), 'name' => $text($box['name'] ?? '')];
            }
            $nodes[$id] = $base + ['type' => self::POSITION, 'boxes' => $boxes ?: [['title' => '', 'name' => '']]];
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

        return [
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
        ];
    }
}
