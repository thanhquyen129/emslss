<?php
/**
 * Mã D.O và số vận đơn: chuỗi nhiều mã, tách bằng dấu phẩy hoặc khoảng trắng.
 * Giữ thứ tự nhập, kể cả mã lặp. Không phụ thuộc database.
 */

const PHUTUNG_CODE_MAX_ITEMS = 400;
const PHUTUNG_CODE_MAX_LEN = 40;

function phutung_parse_codes(string $raw): array
{
    $raw = str_replace(
        ["\xC2\xA0", "\xE3\x80\x80", '，', '、'],
        [' ', ' ', ',', ','],
        $raw
    );
    $parts = preg_split('/[\s,]+/u', $raw, -1, PREG_SPLIT_NO_EMPTY);
    if (!is_array($parts)) {
        return [];
    }
    $out = [];
    foreach ($parts as $part) {
        $part = phutung_normalize_code_token($part);
        if ($part === '') {
            continue;
        }
        $out[] = $part;
    }
    return $out;
}

/** Excel đôi khi trả số nguyên dạng "6013076374.0". */
function phutung_normalize_code_token(string $token): string
{
    $token = trim($token);
    if (preg_match('/^(\d+)\.0+$/', $token, $m)) {
        return $m[1];
    }
    return $token;
}

/**
 * @param array<int,string> $codes
 */
function phutung_validate_codes(array $codes, string $label): ?string
{
    $n = count($codes);
    if ($n > PHUTUNG_CODE_MAX_ITEMS) {
        return $label . ' có ' . $n . ' mã, tối đa ' . PHUTUNG_CODE_MAX_ITEMS . ' mã mỗi ô.';
    }
    foreach ($codes as $i => $code) {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._\/-]{0,39}$/', $code)) {
            continue;
        }
        $shown = mb_substr($code, 0, 48, 'UTF-8');
        if (mb_strlen($code, 'UTF-8') > 48) {
            $shown .= '…';
        }
        return $label . ': mã thứ ' . ($i + 1) . ' (“' . $shown . '”) không hợp lệ. Mỗi mã chỉ gồm chữ, số và ký tự . _ / -, tối đa '
            . PHUTUNG_CODE_MAX_LEN . ' ký tự, cách nhau bằng dấu phẩy hoặc khoảng trắng.';
    }
    return null;
}

/**
 * @param array<int,string> $codes
 */
function phutung_codes_to_storage(array $codes): string
{
    return implode("\n", $codes);
}

/**
 * @return array<int,string>
 */
function phutung_codes_from_storage(string $stored): array
{
    if ($stored === '') {
        return [];
    }
    return phutung_parse_codes($stored);
}

function phutung_codes_to_text(string $stored): string
{
    return implode("\n", phutung_codes_from_storage($stored));
}

/**
 * @param array<int,string> $codes
 */
function phutung_codes_join(array $codes, string $sep = ', '): string
{
    return implode($sep, $codes);
}

/**
 * @param array<int,string> $codes
 */
function phutung_codes_preview(array $codes, int $limit = 2): string
{
    if (!$codes) {
        return '';
    }
    if ($limit < 1) {
        $limit = 1;
    }
    $head = array_slice($codes, 0, $limit);
    $text = implode(', ', $head);
    $more = count($codes) - count($head);
    if ($more > 0) {
        $text .= ' +' . $more;
    }
    return $text;
}

/**
 * Mã xuất hiện từ 2 lần trở lên. Khóa có tiền tố để không bị PHP ép mã số thành int.
 * @param array<int,string> $codes
 * @return array<string,true>
 */
function phutung_codes_duplicate_map(array $codes): array
{
    $seen = [];
    $dups = [];
    foreach ($codes as $code) {
        $key = 'k:' . $code;
        if (isset($seen[$key])) {
            $dups[$key] = true;
        }
        $seen[$key] = true;
    }
    return $dups;
}

/**
 * @param array<int,string> $codes
 */
function phutung_codes_repeat_count(array $codes): int
{
    return count(phutung_codes_duplicate_map($codes));
}
