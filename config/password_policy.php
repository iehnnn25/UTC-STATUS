<?php
/**
 * UTH STATUS — Chính sách độ mạnh mật khẩu dùng chung cho Web & Mobile API.
 */

declare(strict_types=1);

/**
 * Kiểm tra mật khẩu đạt đủ 6 điều kiện bảo mật:
 * - Từ 8 đến 128 ký tự
 * - Có ít nhất 1 chữ in hoa (A-Z)
 * - Có ít nhất 1 chữ in thường (a-z)
 * - Có ít nhất 1 chữ số (0-9)
 * - Có ít nhất 1 ký tự đặc biệt (vd: @, #, $, !, %, *, ...)
 * - Không chứa khoảng trắng
 *
 * @return array{ok:bool, error:?string, checks:array<string,bool>}
 */
function validateStrongPassword(string $password): array
{
    $len = strlen($password);
    $checks = [
        'min_length'    => $len >= 8 && $len <= 128,
        'uppercase'     => preg_match('/[A-Z]/', $password) === 1,
        'lowercase'     => preg_match('/[a-z]/', $password) === 1,
        'digit'         => preg_match('/[0-9]/', $password) === 1,
        'special'       => preg_match('/[^A-Za-z0-9\s]/', $password) === 1,
        'no_whitespace' => preg_match('/\s/', $password) !== 1,
    ];

    $missing = [];
    if ($len > 128) {
        $missing[] = 'tối đa 128 ký tự';
    } elseif ($len < 8) {
        $missing[] = 'ít nhất 8 ký tự';
    }
    if (!$checks['uppercase']) {
        $missing[] = 'chữ in hoa (A-Z)';
    }
    if (!$checks['lowercase']) {
        $missing[] = 'chữ in thường (a-z)';
    }
    if (!$checks['digit']) {
        $missing[] = 'chữ số (0-9)';
    }
    if (!$checks['special']) {
        $missing[] = 'ký tự đặc biệt (@, #, $, !, ...)';
    }
    if (!$checks['no_whitespace']) {
        $missing[] = 'không chứa khoảng trắng';
    }

    if (!empty($missing)) {
        return [
            'ok'     => false,
            'error'  => 'Mật khẩu chưa đạt yêu cầu bảo mật: cần bổ sung ' . implode(', ', $missing) . '.',
            'checks' => $checks,
        ];
    }

    return [
        'ok'     => true,
        'error'  => null,
        'checks' => $checks,
    ];
}
