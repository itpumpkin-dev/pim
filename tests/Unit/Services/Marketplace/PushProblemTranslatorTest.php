<?php

use App\Services\Marketplace\Listings\PushProblemTranslator;

/** the problem / exception messages of the {Platform}ProductSyncServices, as the code writes them */
test('translates every known push problem to Thai, keeping names and labels', function (string $english, string $thai) {
    expect(PushProblemTranslator::th($english))->toBe($thai);
})->with([
    ["Product '42168' is missing a name or price — cannot push to Lazada.", 'สินค้า 42168 ไม่มีชื่อหรือราคา — ส่งขึ้น Lazada ไม่ได้'],
    ["Product 'X-1' has no image — Shopee requires at least one.", 'สินค้า X-1 ไม่มีรูป — Shopee ต้องมีรูปสินค้าอย่างน้อย 1 รูป'],
    ["Product 'X-1' has no image — TikTok requires at least one main image.", 'สินค้า X-1 ไม่มีรูป — TikTok ต้องมีรูปสินค้าอย่างน้อย 1 รูป'],
    ["Shop 'Pumpkin Official' has no enabled Shopee logistics channel — cannot push.", 'ร้าน Pumpkin Official ยังไม่ได้เปิดช่องทางขนส่งของ Shopee — ส่งไม่ได้'],
    ["Product 'X-1' has no brand mapped to Lazada yet — map it via the Master Brand page, or via this page's 'brand' attribute row.", 'สินค้า X-1 ยังไม่ได้ผูกแบรนด์กับแบรนด์ของ Lazada — ผูกที่หน้ามาสเตอร์แบรนด์ หรือแถว brand ในหน้าจับคู่แอตทริบิวต์'],
    ["Product 'X-1' has no brand mapped to a TikTok brand yet.", 'สินค้า X-1 ยังไม่ได้ผูกแบรนด์กับแบรนด์ของ TikTok'],
    ["Product 'X-1' has no brand mapped to a WooCommerce brand of this site yet.", 'สินค้า X-1 ยังไม่ได้ผูกแบรนด์กับแบรนด์ของ WooCommerce'],
    ["Product 'X-1' has no category mapped to a Shopee category yet.", 'สินค้า X-1 ยังไม่ได้ผูกหมวดหมู่กับหมวดหมู่ของ Shopee'],
    [
        'Cannot push to Lazada — missing mandatory field(s): Input Voltage (input_voltage), Price (price).',
        'ส่งขึ้น Lazada ไม่ได้ — ช่องบังคับที่ยังไม่มีค่า: Input Voltage (input_voltage), Price (price)',
    ],
    [
        "Cannot push to Lazada — missing mandatory field(s): Price (price); value(s) not in Lazada's current dropdown for: Color (Red) — re-check the option mapping for this attribute (Lazada may have changed its option list).",
        'ส่งขึ้น Lazada ไม่ได้ — ช่องบังคับที่ยังไม่มีค่า: Price (price); ค่าที่ไม่มีในตัวเลือกปัจจุบันของ Lazada: Color (Red) — ตรวจการจับคู่ตัวเลือกของแอตทริบิวต์นี้อีกครั้ง (Lazada อาจเปลี่ยนรายการตัวเลือก)',
    ],
    [
        'Shopee category requires attribute(s) this app has no data for and cannot auto-fill: TIS No., Voltage — often a regulatory requirement (e.g. Thai TIS certification) for this category. Provide these manually or map this product to a less-restricted category instead.',
        'หมวดหมู่ของ Shopee บังคับแอตทริบิวต์ที่สินค้านี้ยังไม่มีค่า: TIS No., Voltage — มักเป็นข้อกำหนดของหมวดนี้ (เช่น เลข มอก.) กรอกค่าในสินค้า หรือผูกกับหมวดหมู่อื่นแทน',
    ],
    [
        'TikTok category requires product attribute(s) this app has no data for and cannot auto-fill: Warranty Type — map these on the "จับคู่เนื้อหา TikTok" mapping page.',
        'หมวดหมู่ของ TikTok บังคับแอตทริบิวต์ที่สินค้านี้ยังไม่มีค่า: Warranty Type — ผูกที่หน้าจับคู่เนื้อหา TikTok หรือกรอกค่าในสินค้า',
    ],
    ["Shop 'Web' has no WooCommerce site — choose one on the WooCommerce Connection page.", 'ร้าน Web ยังไม่ได้เลือกเว็บไซต์ WooCommerce — เลือกที่หน้าการเชื่อมต่อ WooCommerce'],
    ["The mapped WooCommerce category (#12) is not one of this site's — re-sync and map it again.", 'หมวดหมู่ WooCommerce ที่ผูกไว้ (#12) ไม่ใช่ของเว็บไซต์นี้ — ซิงค์แล้วผูกใหม่'],
    ["The mapped WooCommerce brand (#7) is not one of this site's — re-sync and map it again.", 'แบรนด์ WooCommerce ที่ผูกไว้ (#7) ไม่ใช่ของเว็บไซต์นี้ — ซิงค์แล้วผูกใหม่'],
    // not known: kept
    ['Something new went wrong.', 'Something new went wrong.'],
]);
