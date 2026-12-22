<?php

namespace App\Services\Marketplace\Listings;

/**
 * Thai for what a payload preview reports a push would stop on (the {Platform}ProductSyncService
 * problem / exception messages, English in the code and in the push's own errors and logs). Read by
 * people on the "จัดการ" dialog's Payload section and Raw JSON › Payload; a message not known here is
 * kept as it is. Names, SKUs and attribute labels inside a message are kept.
 */
class PushProblemTranslator
{
    /** @var array<string, string> pattern => replacement, first match wins */
    private const PATTERNS = [
        "/^Product '(.+)' is missing a name or price — cannot push to (\\w+)\\.$/u" => 'สินค้า $1 ไม่มีชื่อหรือราคา — ส่งขึ้น $2 ไม่ได้',
        "/^Product '(.+)' has no image — (\\w+) requires at least one(?: main image)?\\.$/u" => 'สินค้า $1 ไม่มีรูป — $2 ต้องมีรูปสินค้าอย่างน้อย 1 รูป',
        "/^Shop '(.+)' has no enabled Shopee logistics channel — cannot push\\.$/u" => 'ร้าน $1 ยังไม่ได้เปิดช่องทางขนส่งของ Shopee — ส่งไม่ได้',
        "/^Product '(.+)' has no brand mapped to Lazada yet — .*$/u" => 'สินค้า $1 ยังไม่ได้ผูกแบรนด์กับแบรนด์ของ Lazada — ผูกที่หน้ามาสเตอร์แบรนด์ หรือแถว brand ในหน้าจับคู่แอตทริบิวต์',
        "/^Product '(.+)' has no brand mapped to a (\\w+) brand( of this site)? yet\\.$/u" => 'สินค้า $1 ยังไม่ได้ผูกแบรนด์กับแบรนด์ของ $2',
        "/^Product '(.+)' has no category mapped to a (\\w+) category( of this site)? yet\\.$/u" => 'สินค้า $1 ยังไม่ได้ผูกหมวดหมู่กับหมวดหมู่ของ $2',
        '/^Shopee category requires attribute\\(s\\) this app has no data for and cannot auto-fill: (.*?) — often .*$/su' => 'หมวดหมู่ของ Shopee บังคับแอตทริบิวต์ที่สินค้านี้ยังไม่มีค่า: $1 — มักเป็นข้อกำหนดของหมวดนี้ (เช่น เลข มอก.) กรอกค่าในสินค้า หรือผูกกับหมวดหมู่อื่นแทน',
        '/^TikTok category requires product attribute\\(s\\) this app has no data for and cannot auto-fill: (.*?) — map these.*$/su' => 'หมวดหมู่ของ TikTok บังคับแอตทริบิวต์ที่สินค้านี้ยังไม่มีค่า: $1 — ผูกที่หน้าจับคู่เนื้อหา TikTok หรือกรอกค่าในสินค้า',
        "/^Shop '(.+)' has no WooCommerce site — .*$/u" => 'ร้าน $1 ยังไม่ได้เลือกเว็บไซต์ WooCommerce — เลือกที่หน้าการเชื่อมต่อ WooCommerce',
        "/^The mapped WooCommerce category \\(#(\\d+)\\) is not one of this site's — .*$/u" => 'หมวดหมู่ WooCommerce ที่ผูกไว้ (#$1) ไม่ใช่ของเว็บไซต์นี้ — ซิงค์แล้วผูกใหม่',
        "/^The mapped WooCommerce brand \\(#(\\d+)\\) is not one of this site's — .*$/u" => 'แบรนด์ WooCommerce ที่ผูกไว้ (#$1) ไม่ใช่ของเว็บไซต์นี้ — ซิงค์แล้วผูกใหม่',
    ];

    public static function th(string $message): string
    {
        // Lazada's own check of its category schema: one message, several parts
        if (str_starts_with($message, 'Cannot push to Lazada — ')) {
            return strtr(rtrim($message, '.'), [
                'Cannot push to Lazada — ' => 'ส่งขึ้น Lazada ไม่ได้ — ',
                'missing mandatory field(s): ' => 'ช่องบังคับที่ยังไม่มีค่า: ',
                "value(s) not in Lazada's current dropdown for: " => 'ค่าที่ไม่มีในตัวเลือกปัจจุบันของ Lazada: ',
                ' — re-check the option mapping for this attribute (Lazada may have changed its option list)' => ' — ตรวจการจับคู่ตัวเลือกของแอตทริบิวต์นี้อีกครั้ง (Lazada อาจเปลี่ยนรายการตัวเลือก)',
            ]);
        }
        foreach (self::PATTERNS as $pattern => $replacement) {
            if (preg_match($pattern, $message) === 1) {
                return (string) preg_replace($pattern, $replacement, $message);
            }
        }

        return $message;
    }
}
