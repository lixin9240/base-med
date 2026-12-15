<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;

/**
 * 媒体地址统一解析（OSS 域名 ↔ CDN 播放域名）
 *
 * 数据库保存 OSS 原始完整地址；对外输出时只把域名替换成 CDN 域名，路径与查询参数原样保留。
 * CDN 域名变更只改 .env 的 OSS_CDN_URL，不涉及数据迁移。
 */
final class MediaUrl
{
    /**
     * 存储地址 → 对外播放地址（CDN）
     *
     * - 空值返回空串
     * - 已是 CDN 地址：原样返回，不重复转换
     * - OSS 地址：只替换域名，路径与查询参数保留
     * - 相对 Object Key（历史中间态数据）：拼 CDN 域名
     * - 第三方外链：原样返回，不做任何改写
     */
    public static function cdnUrl(?string $urlOrKey): string
    {
        $value = self::normalize($urlOrKey);

        if ($value === '') {
            return '';
        }

        // 相对 Object Key：没有可替换的域名，直接拼；CDN 未配置时回退 OSS 直链
        if (! self::isAbsolute($value)) {
            $cdn = self::cdnDomain();

            return $cdn === '' ? self::ossUrl($value) : $cdn . '/' . ltrim($value, '/');
        }

        // 第三方外链不动
        if (! self::isOwnedHost($value)) {
            return $value;
        }

        $cdn = self::cdnDomain();

        // 未配置 CDN 或已经是 CDN 地址：原样返回
        if ($cdn === '' || self::isUnderHost($value, $cdn)) {
            return $value;
        }

        return self::swapHost($value, $cdn);
    }

    /**
     * 对外地址 → 落库用的存储地址（保证库里始终是 OSS 原始地址）
     *
     * 只把 CDN 域名换回 OSS 域名；OSS 地址、相对 Key、外链原样返回。
     */
    public static function storageUrl(?string $urlOrKey): string
    {
        $value = self::normalize($urlOrKey);

        if ($value === '' || ! self::isAbsolute($value)) {
            return $value;
        }

        if (! self::isUnderHost($value, self::cdnDomain())) {
            return $value;
        }

        $oss = self::ossDomain();

        return $oss === '' ? $value : self::swapHost($value, $oss);
    }

    /**
     * CDN 播放域名（已补协议、去尾部斜杠），未配置返回空串
     */
    public static function cdnDomain(): string
    {
        $domain = trim((string) config('media.oss_cdn_url'));

        if ($domain === '') {
            return '';
        }

        if (! preg_match('#^https?://#i', $domain)) {
            $domain = 'https://' . $domain;
        }

        return rtrim($domain, '/');
    }

    /**
     * OSS 域名（优先取 filesystems.disks.oss.url，缺省时按 bucket + endpoint 拼）
     */
    public static function ossDomain(): string
    {
        $url = trim((string) config('filesystems.disks.oss.url'));

        if ($url !== '') {
            return rtrim($url, '/');
        }

        $bucket = trim((string) config('filesystems.disks.oss.bucket'));
        $endpoint = trim((string) config('filesystems.disks.oss.endpoint'));

        if ($bucket === '' || $endpoint === '') {
            return '';
        }

        $host = (string) (parse_url($endpoint, PHP_URL_HOST) ?: $endpoint);

        return 'https://' . $bucket . '.' . $host;
    }

    /**
     * 生成 OSS 直链（相对 Key 兜底，CDN 未配置时使用）
     */
    public static function ossUrl(string $key): string
    {
        $key = ltrim($key, '/');

        try {
            return (string) Storage::disk('oss')->url($key);
        } catch (\Throwable) {
            // OSS 未配置（本地调试）时不让地址解析把业务接口拖挂
            return $key;
        }
    }

    /**
     * 去首尾空白
     */
    private static function normalize(?string $value): string
    {
        return trim((string) $value);
    }

    /**
     * 是否为带域名的绝对地址（含协议相对地址 //host/path）
     */
    private static function isAbsolute(string $value): bool
    {
        return (bool) preg_match('#^(?:https?:)?//#i', $value);
    }

    /**
     * 只替换协议与域名部分，路径、查询参数、锚点原样保留
     */
    private static function swapHost(string $url, string $domain): string
    {
        return (string) preg_replace('#^(?:https?:)?//[^/?\#]*#i', $domain, $url, 1);
    }

    /**
     * 地址是否属于本 Bucket（OSS 域名或已配置的 CDN 域名）
     */
    private static function isOwnedHost(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        if ($host === '') {
            return false;
        }

        // 阿里云 OSS 域名：<bucket>.oss-cn-xxx.aliyuncs.com
        if (str_ends_with($host, '.aliyuncs.com')) {
            return true;
        }

        return self::isUnderHost($url, self::ossDomain())
            || self::isUnderHost($url, self::cdnDomain())
            || self::isUnderHost($url, (string) config('filesystems.disks.oss.endpoint'));
    }

    /**
     * 地址是否落在给定域名下（含子域名，按「域名或 .域名」结尾匹配）
     */
    private static function isUnderHost(string $url, string $domain): bool
    {
        if ($domain === '') {
            return false;
        }

        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $target = strtolower((string) (parse_url($domain, PHP_URL_HOST) ?: $domain));
        $target = ltrim($target, '.');

        if ($host === '' || $target === '') {
            return false;
        }

        return $host === $target || str_ends_with($host, '.' . $target);
    }
}
