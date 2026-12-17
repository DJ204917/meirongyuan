<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\http\ApiError;
use app\common\model\CatalogRead;
use Predis\Client;

final class CatalogService
{
    private const ISSUE_EFFICACY = [
        'acne' => 'acne', 'pore' => 'pore', 'spot' => 'spot',
        'redness' => 'redness', 'blackhead' => 'cleanse', 'dull' => 'brighten',
    ];

    public function __construct(private CatalogRead $catalog)
    {
    }

    public function categories(string $top, int $store = 0): array
    {
        $parent = null;
        $section = $top === 'face' ? 1 : 2;
        foreach ($this->catalog->topCategories($store) as $category) {
            if ((int) $category['top'] === $section) {
                $parent = $category;
                break;
            }
        }
        $categories = $parent ? $this->catalog->subcategories((int) $parent['id'], $section,$store) : [];
        if ($categories) {
            $projects = $this->catalog->projects(array_column($categories, 'id'),$store);
            $public = [];
            if ($projects) {
                $projects = $this->localProjects($projects, $store);
                [$steps, $stats, $showDuration] = $this->overview($projects, $store);
                foreach ($projects as $project) {
                    $rows = $steps[$project['id']] ?? [];
                    $info = $this->projectData($project, $rows, $stats, $showDuration);
                    if ($info['can_configure']) {
                        $public[$project['category_id']][] = $info;
                    }
                }
            }
            foreach ($categories as &$category) {
                $category['projects'] = $public[$category['id']] ?? [];
            }
            unset($category);
        }
        return ['top' => $top, 'category' => $parent, 'categories' => $categories];
    }

    public function detail(int $id, int $store = 0): array
    {
        $project = $this->requireProject($id, $store);
        [$steps, $stats, $showDuration] = $this->overview([$project], $store);
        $rows = $steps[$id] ?? [];
        return [
            'project' => $this->projectData($project, $rows, $stats, $showDuration),
            'steps' => array_map(fn (array $row) => $this->stepData($row, $showDuration) + [
                'product_count' => (int) ($stats[$row['id']]['product_count'] ?? 0),
            ], $rows),
        ];
    }

    /** P04 每次返回当前工序及经校验的已选清单。 */
    public function step(int $id, int $number, array $chosen, ?int $candidate, string $scanId, string $memberId, int $store = 0): array
    {
        $project = $this->requireProject($id, $store);
        [$steps, $stats, $showDuration, $storeOptions] = $this->overview([$project], $store);
        $rows = $steps[$id] ?? [];
        $project = $this->projectData($project, $rows, $stats, $showDuration);
        if (!$project['can_configure']) {
            throw new ApiError(409, 2001, '此项目的工序或产品暂不可用，请刷新项目');
        }
        $index = $number - 1;
        if (!isset($rows[$index]) || count($chosen) !== $index) {
            throw new ApiError(409, 2002, '请按顺序完成前面的工序');
        }

        $current = $this->stepData($rows[$index], $showDuration);
        $prior = array_slice($rows, 0, $index);
        $options = $store ? $storeOptions : $this->catalog->options($current['id'], array_column($prior, 'id'), $chosen);
        $byStep = [];
        foreach ($options as $option) {
            $byStep[$option['step_id']][$option['id']] = $option;
        }
        $cart = [];
        $cents = 0;
        $minutes = 0;
        foreach ($prior as $position => $step) {
            $product = $byStep[$step['id']][$chosen[$position]] ?? null;
            if (!$product) {
                throw new ApiError(409, 2001, '已选产品有变动，请重新选配');
            }
            $cart[] = [
                'step_id' => (int) $step['id'], 'step_no' => (int) $step['step_no'], 'step_name' => $step['name'],
                'product_id' => (int) $product['id'], 'product_name' => $product['name'],
                'price' => $product['price'], 'duration' => (int) $product['duration'],
                'show_duration' => (int) ($showDuration && $step['show_duration']),
            ];
            $cents += $this->cents($product['price']);
            $minutes += (int) $product['duration'];
        }

        $currentOptions = $byStep[$current['id']] ?? [];
        if (!$currentOptions || ($candidate !== null && !isset($currentOptions[$candidate]))) {
            throw new ApiError(409, 2001, '本步产品有变动，请刷新选配');
        }
        $selection = $candidate !== null ? $currentOptions[$candidate] : $this->defaultOption($currentOptions);
        $recommended = $scanId === '' || !$project['need_scan'] ? null
            : $this->recommend($scanId, $memberId, $current['id'], $currentOptions, $store);
        $products = [];
        foreach ($currentOptions as $option) {
            $productId = (int) $option['id'];
            $products[] = [
                'id' => $productId, 'product_code' => $option['product_code'], 'name' => $option['name'],
                'image' => $option['image'], 'price' => $option['price'], 'duration' => (int) $option['duration'],
                'recommended' => (int) ($recommended === $productId), 'selected' => (int) ($selection['id'] === $option['id']),
                'skin_types' => preg_split('/\s*,\s*/', $option['skin_types'] ?? '', -1, PREG_SPLIT_NO_EMPTY),
                'points_exchange' => (int) $option['point_exchange'],
            ];
        }
        $last = $number === $project['step_count'];
        return [
            'project' => $project, 'step' => $current, 'products' => $products, 'cart' => $cart,
            'scan_usable' => $scanId !== '' && (bool) $this->catalog->scan($scanId, $memberId),
            'amount' => [
                'total' => $this->money($cents + $this->cents($selection['price'])),
                'duration_total' => $minutes + (int) $selection['duration'], 'item_count' => $number,
            ],
            'nav' => ['prev' => $number > 1 ? $number - 1 : null, 'next' => $last ? null : $number + 1,
                'next_name' => $last ? null : $rows[$index + 1]['name'], 'is_last' => (int) $last],
        ];
    }

    private function requireProject(int $id, int $store): array
    {
        $project = $this->catalog->project($id,$store);
        $rows = $project ? $this->localProjects([$project], $store) : [];
        return $rows[0] ?? throw new ApiError(404, 2001, '该护理项目暂不可用，请返回项目列表');
    }

    private function localProjects(array $projects, int $store): array
    {
        $local = $this->catalog->overrides($store, 'project', array_column($projects, 'id'));
        $list = [];
        foreach ($projects as $row) {
            $row = array_replace($row, $local[$row['id']] ?? []);
            if ((int)($row['status'] ?? 1) !== 1) continue;
            if ((int)$row['top'] === 2) $row['need_scan'] = 0;
            $list[] = $row;
        }
        if ($local) usort($list, fn($a,$b)=>[$a['sort'],$a['id']] <=> [$b['sort'],$b['id']]);
        return $list;
    }

    private function overview(array $projects, int $store): array
    {
        $grouped = $this->catalog->publishedStepsByProject(array_column($projects, 'id'), $store);
        $visible = [];
        foreach ($grouped as $group) {
            foreach ($group as $row) $visible[] = $row['id'];
        }
        $options = $store ? $this->catalog->storeOptions($visible, $store) : [];
        $stats = !$store && $visible ? array_column($this->catalog->optionStats($visible), null, 'step_id') : [];
        foreach ($options as $row) {
            $id = $row['step_id'];
            $stats[$id]['product_count'] = ($stats[$id]['product_count'] ?? 0) + 1;
            if (!isset($stats[$id]['min_price']) || $this->cents($row['price']) < $this->cents($stats[$id]['min_price'])) {
                $stats[$id]['min_price'] = $row['price'];
            }
        }
        $showDuration = (bool) ($this->catalog->homeSettings($store)['show_duration'] ?? true);
        return [$grouped, $stats, $showDuration, $options];
    }

    private function projectData(array $project, array $rows, array $stats, bool $showDuration): array
    {
        $available = (bool) $rows;
        $minimum = 0;
        foreach ($rows as $index => $row) {
            $showDuration = $showDuration && (bool) $row['show_duration'];
            $stat = $stats[$row['id']] ?? null;
            if ($index + 1 !== (int) $row['step_no'] || !$stat) {
                $available = false;
            }
            if ($stat) {
                $minimum += $this->cents($stat['min_price']);
            }
        }
        return $project + [
            'step_count' => count($rows), 'price_from' => $available ? $this->money($minimum) : null,
            'can_configure' => $available,
            'show_duration' => $showDuration,
        ];
    }

    private function stepData(array $row, bool $showDuration): array
    {
        return ['id' => (int) $row['id'], 'no' => (int) $row['step_no'], 'name' => $row['name'],
            'description' => $row['description'], 'show_duration' => (int) ($showDuration && $row['show_duration'])];
    }

    private function defaultOption(array $options): array
    {
        foreach ($options as $option) {
            if ((int) $option['is_default'] === 1) {
                return $option;
            }
        }
        return reset($options);
    }

    private function recommend(string $scanId, string $memberId, int $stepId, array $options, int $store): ?int
    {
        $scan = $this->catalog->scan($scanId, $memberId);
        if (!$scan) {
            return null;
        }
        $issues = json_decode($scan['issue_json'] ?? '[]', true);
        $keys = is_array($issues) ? array_column($issues, 'key') : [];
        $rules = $this->catalog->recommendationRules($stepId,$store);
        $local = $this->catalog->overrides($store, 'recommend', array_column($rules, 'id'));
        foreach ($rules as &$rule) $rule = array_replace($rule, $local[$rule['id']] ?? []);
        unset($rule);
        usort($rules, fn($a,$b)=>[-$a['weight'],$a['id']] <=> [-$b['weight'],$b['id']]);
        foreach ($rules as $rule) {
            if ((int)$rule['status'] !== 1) continue;
            $match = (int) $rule['rule_type'] === 1
                ? $rule['match_key'] === $scan['skin_type']
                : in_array($rule['match_key'], $keys, true);
            if ($match && isset($options[$rule['product_id']])) {
                return (int) $rule['product_id'];
            }
        }
        return $this->autoRecommend($scan, $options, $scanId, $stepId);
    }

    /** 自动推荐：特性命中计分，并列取较高半价池随机，结果按面诊+工序缓存（业务规则 §15）。 */
    private function autoRecommend(array $scan, array $options, string $scanId, int $stepId): ?int
    {
        $redis = $this->redis();
        $cacheKey = 'face:rec:' . $scanId . ':' . $stepId;
        $cached = $redis->get($cacheKey);
        if ($cached !== null && isset($options[(int) $cached])) {
            return (int) $cached;
        }
        $wanted = [];
        $issues = json_decode($scan['issue_json'] ?? '[]', true);
        foreach (is_array($issues) ? $issues : [] as $issue) {
            $efficacy = self::ISSUE_EFFICACY[$issue['key'] ?? ''] ?? null;
            if ($efficacy !== null) $wanted[$efficacy] = true;
        }
        $metrics = json_decode($scan['metrics_json'] ?? '[]', true);
        $metrics = is_array($metrics) ? $metrics : [];
        if ((int) ($metrics['water_pct'] ?? 100) < 45) $wanted['hydration'] = true;
        if ((int) ($metrics['collagen_level'] ?? 5) <= 2) $wanted['firming'] = true;
        $top = 0;
        $best = [];
        foreach ($options as $option) {
            $score = 2 * count(array_intersect($this->splitList($option['efficacy'] ?? ''), array_keys($wanted)));
            if (in_array($scan['skin_type'], $this->splitList($option['skin_types'] ?? ''), true)) $score += 1;
            if ($score <= 0) continue;
            if ($score > $top) {
                $top = $score;
                $best = [];
            }
            if ($score === $top) $best[] = $option;
        }
        if (!$best) $best = [$this->defaultOption($options)];
        usort($best, fn($a, $b) => $this->cents($b['price']) <=> $this->cents($a['price']));
        $pool = array_slice($best, 0, intdiv(count($best) + 1, 2));
        $picked = (int) $pool[random_int(0, count($pool) - 1)]['id'];
        $redis->setex($cacheKey, (int) config('face.task_ttl'), (string) $picked);
        return $picked;
    }

    private function splitList(?string $value): array
    {
        return preg_split('/\s*,\s*/', (string) $value, -1, PREG_SPLIT_NO_EMPTY);
    }

    private function redis(): Client
    {
        return new Client(array_filter([
            'host' => config('customer.redis_host'), 'port' => config('customer.redis_port'),
            'password' => config('customer.redis_pass'), 'timeout' => 1.5, 'read_write_timeout' => 3,
        ]));
    }

    private function cents(string $price): int
    {
        return (int) str_replace('.', '', $price);
    }

    private function money(int $cents): string
    {
        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }
}
