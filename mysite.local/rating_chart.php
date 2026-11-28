<?php
// rating_chart.php — рисует SVG-график динамики рейтинга

function buildRatingChart(array $points): string {
    $n = count($points);
    if ($n === 0) {
        return '';
    }

    $W = 340; $H = 180;
    $padL = 44; $padR = 12; $padT = 16; $padB = 28;
    $iw = $W - $padL - $padR;
    $ih = $H - $padT - $padB;

    $ratings = array_column($points, 'rating');
    $min = (float)min($ratings);
    $max = (float)max($ratings);

    // Минимальный диапазон, чтобы одна точка или ровная линия не слипались в ноль
    if ($max - $min < 40) {
        $mid = ($max + $min) / 2;
        $min = $mid - 20;
        $max = $mid + 20;
    }

    // Небольшой запас сверху и снизу
    $span = $max - $min;
    $min -= $span * 0.1;
    $max += $span * 0.1;
    $span = $max - $min;

    $x = function (int $i) use ($n, $padL, $iw) {
        return $n === 1 ? $padL + $iw / 2 : $padL + $iw * $i / ($n - 1);
    };
    $y = function (float $r) use ($min, $span, $padT, $ih) {
        return $padT + $ih * (1 - ($r - $min) / $span);
    };

    // Координаты точек
    $coords = [];
    foreach ($points as $i => $p) {
        $coords[] = [$x($i), $y($p['rating']), $p['rating'], $p['date']];
    }

    $svg  = '<svg viewBox="0 0 ' . $W . ' ' . $H . '" xmlns="http://www.w3.org/2000/svg" role="img" aria-label="Динамика рейтинга">';

    // Градиент заливки под линией
    $svg .= '<defs><linearGradient id="chartFill" x1="0" y1="0" x2="0" y2="1">'
        . '<stop offset="0%" stop-color="#38bdf8" stop-opacity="0.35"/>'
        . '<stop offset="100%" stop-color="#38bdf8" stop-opacity="0"/>'
        . '</linearGradient></defs>';

    // Сетка: три горизонтальные полосы
    $gridRatings = [round($max - $span * 0.1), round(($min + $max) / 2), round($min + $span * 0.1)];
    foreach ($gridRatings as $gr) {
        $gy = $y($gr);
        $svg .= '<line x1="' . $padL . '" y1="' . round($gy, 1) . '" x2="' . ($W - $padR) . '" y2="' . round($gy, 1) . '" stroke="rgba(255,255,255,0.08)" stroke-width="1"/>';
        $svg .= '<text x="' . ($padL - 6) . '" y="' . round($gy + 3, 1) . '" fill="#8ea1b5" font-size="9" text-anchor="end">' . $gr . '</text>';
    }

    // Точки и линия
    if ($n >= 2) {
        $line = 'M ' . round($coords[0][0], 1) . ' ' . round($coords[0][1], 1);
        foreach ($coords as $c) {
            $line .= ' L ' . round($c[0], 1) . ' ' . round($c[1], 1);
        }
        $area = $line
            . ' L ' . round($coords[$n - 1][0], 1) . ' ' . ($padT + $ih)
            . ' L ' . round($coords[0][0], 1) . ' ' . ($padT + $ih)
            . ' Z';

        $svg .= '<path d="' . $area . '" fill="url(#chartFill)"/>';
        $svg .= '<path d="' . $line . '" fill="none" stroke="#38bdf8" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/>';
    }

    foreach ($coords as $c) {
        [$cx, $cy, $rating, $date] = $c;
        $svg .= '<circle cx="' . round($cx, 1) . '" cy="' . round($cy, 1) . '" r="3.5" fill="#7dd3fc" stroke="#0b1626" stroke-width="1.5">'
            . '<title>' . htmlspecialchars($date . ' — рейтинг ' . $rating, ENT_QUOTES, 'UTF-8') . '</title>'
            . '</circle>';
        $svg .= '<text x="' . round($cx, 1) . '" y="' . round($cy - 8, 1) . '" fill="#b6c5d6" font-size="9" text-anchor="middle">' . $rating . '</text>';
    }

    // Подписи дат: первая, средняя и последняя точки
    $dateIndexes = $n === 1 ? [0] : array_unique([0, intdiv($n - 1, 2), $n - 1]);
    foreach ($dateIndexes as $i) {
        $cx = $coords[$i][0];
        $svg .= '<text x="' . round($cx, 1) . '" y="' . ($padT + $ih + 16) . '" fill="#64748b" font-size="9" text-anchor="middle">'
            . htmlspecialchars($points[$i]['date'], ENT_QUOTES, 'UTF-8')
            . '</text>';
    }

    $svg .= '</svg>';

    return $svg;
}
