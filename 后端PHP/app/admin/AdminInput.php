<?php
declare(strict_types=1);

namespace app\admin;

use DateTimeImmutable;
use think\Request;

final class AdminInput
{
    public static function body(Request $request): array
    {
        $raw = $request->getInput();
        $data = $request->contentType() === 'application/json' && strlen($raw) <= 262144 ? json_decode($raw, true, 24) : null;
        if (!is_array($data) || array_is_list($data)) AdminScope::invalid('请提交 JSON 表单');
        $id = $data['request_id'] ?? '';
        if (!is_string($id) || !preg_match('/\A[A-Za-z0-9_-]{16,64}\z/', $id)) AdminScope::invalid('请求编号格式不正确');
        $request->withMiddleware(['validated_request_id' => $id]);
        return $data;
    }

    public static function id(mixed $value, bool $optional = false): int
    {
        if ($optional && ($value === '' || $value === null || $value === 0 || $value === '0')) return 0;
        return self::integer($value, 1, PHP_INT_MAX, '编号');
    }

    /** 首页配置行编号：0 横幅、正数入口、-1..-8 推荐位与团队槽。 */
    public static function homeId(mixed $value): int
    {
        if ((is_int($value) || (is_string($value) && preg_match('/\A-?\d+\z/', $value))) && (int)$value >= -8) {
            return (int)$value;
        }
        AdminScope::invalid('首页配置编号不正确');
    }

    public static function text(mixed $value, int $limit, string $label, bool $required = false): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen(trim($value)) > $limit
            || ($required && trim($value) === '')) AdminScope::invalid($label . '格式不正确');
        return trim($value);
    }

    public static function integer(mixed $value, int $min, int $max, string $label): int
    {
        if ((!is_int($value) && !is_string($value)) || filter_var($value, FILTER_VALIDATE_INT,
            ['options' => ['min_range' => $min, 'max_range' => $max]]) === false) AdminScope::invalid($label . '超出范围');
        return (int) $value;
    }

    public static function cents(mixed $value, string $label, bool $signed = false): int
    {
        if ((!is_string($value) && !is_int($value)) || !preg_match('/\A' . ($signed ? '-?' : '') . '\d{1,8}(?:\.\d{1,2})?\z/', (string) $value)) {
            AdminScope::invalid($label . '须为最多两位小数的金额');
        }
        $raw = (string)$value;
        [$whole, $fraction] = array_pad(explode('.', ltrim($raw,'-'), 2), 2, '');
        return ((int)$whole * 100 + (int)str_pad($fraction, 2, '0')) * (str_starts_with($raw, '-') ? -1 : 1);
    }

    public static function money(int $cents): string
    {
        $absolute = abs($cents);
        return ($cents < 0 ? '-' : '') . sprintf('%d.%02d', intdiv($absolute, 100), $absolute % 100);
    }

    public static function date(mixed $value, string $label): string
    {
        $date = is_string($value) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
        if (!$date || $date->format('Y-m-d') !== $value) AdminScope::invalid($label . '日期格式不正确');
        return $value;
    }

    public static function fields(array $input, array $definitions): array
    {
        $result = [];
        foreach ($definitions as $key => [$label, $kind]) {
            if (!array_key_exists($key, $input)) continue;
            $v = $input[$key];
            $argument = $definitions[$key][2] ?? null;
            $result[$key] = match ($kind) {
                'text','long','required' => self::text($v, $argument, $label, $kind === 'required' || $key === 'content'),
                'code' => self::code($v, $argument, $label),
                'image' => self::image($v, $label),
                'video' => self::video($v, $label),
                'ref' => self::id($v, true),
                'enum' => self::choice($v, $argument, $label),
                'int' => self::integer($v, 0, $argument, $label),
                'optional-int' => ($v === '' || $v === null) ? null : self::integer($v, 0, $argument, $label),
                'money' => self::money(self::cents($v, $label)),
                'optional-money' => ($v === '' || $v === null) ? null : self::money(self::cents($v, $label)),
                'date' => ($v === '' || $v === null) ? null : self::date($v, $label),
                'skins' => self::skins($v),
                'efficacy' => self::efficacy($v),
                'phone' => self::phone($v),
                'password' => $v === '' ? '' : self::password($v),
                'stores' => self::stores($v),
            };
        }
        return $result;
    }

    private static function code(mixed $v, int $limit, string $label): string
    {
        if (!is_string($v) || !preg_match('/\A[a-zA-Z0-9_.-]{1,' . $limit . '}\z/', $v)) AdminScope::invalid($label . '格式不正确');
        return $v;
    }

    private static function image(mixed $v, string $label): string
    {
        $value = self::text($v, 255, $label);
        if ($value !== '' && !preg_match('~\A(?:https://[^/\s]+/|/assets/|/uploads/catalog/)[^\s<>"\x27]+\z~', $value)) {
            AdminScope::invalid($label . '请使用 HTTPS 图片地址或项目素材');
        }
        return $value;
    }

    private static function video(mixed $v, string $label): string
    {
        $value = self::text($v, 255, $label);
        if ($value !== '' && !preg_match('~\A(?:https://[^/\s]+/|/assets/video/|/uploads/video/)[^\s<>"\x27]+\.mp4\z~', $value)) {
            AdminScope::invalid($label . '请使用 HTTPS 视频地址或项目素材（mp4）');
        }
        return $value;
    }

    private static function choice(mixed $v, array $options, string $label): int|string
    {
        if ((!is_string($v) && !is_int($v)) || !array_key_exists($v, $options)) AdminScope::invalid($label . '选项无效');
        return is_numeric($v) ? (int)$v : $v;
    }

    private static function skins(mixed $v): string
    {
        $types = array_values(array_filter(explode(',', self::text($v, 32, '适用肤质'))));
        if (array_diff($types, ['dry','oily','normal','mixed'])) AdminScope::invalid('肤质选项无效');
        return implode(',', array_unique($types));
    }

    private static function efficacy(mixed $v): string
    {
        $keys = array_values(array_filter(explode(',', self::text($v, 64, '功效特性'))));
        if (array_diff($keys, ['hydration','firming','acne','pore','spot','redness','cleanse','brighten'])) AdminScope::invalid('功效特性选项无效');
        return implode(',', array_unique($keys));
    }

    private static function phone(mixed $v): string
    {
        $value = self::text($v, 11, '手机号');
        if ($value !== '' && !preg_match('/\A1[3-9]\d{9}\z/', $value)) AdminScope::invalid('请输入 11 位中国大陆手机号');
        return $value;
    }

    private static function password(mixed $v): string
    {
        if (!is_string($v) || !mb_check_encoding($v, 'UTF-8') || mb_strlen($v, 'UTF-8') < 6
            || mb_strlen($v, 'UTF-8') > 12 || str_contains($v, "\0")) AdminScope::invalid('密码须为 6 至 12 个字符');
        return $v;
    }

    private static function stores(mixed $v): array
    {
        if (!is_array($v) || !array_is_list($v) || count($v) > 100) AdminScope::invalid('门店名单格式不正确');
        return array_values(array_unique(array_map(fn($id) => self::id($id), $v)));
    }
}

