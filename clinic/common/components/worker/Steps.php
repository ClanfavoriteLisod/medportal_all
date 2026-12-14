<?php

declare(strict_types=1);

namespace common\components\worker;

use Yii;

/**
 * Ход обработки по шагам для показа сотруднику — общий вид для видео и выгрузки для описания (как у исследований, StudyPipeline):
 * шаги [название, состояние, пояснение] → итог для шаблона patient/_study-steps (overall, overallState, percent, current, step).
 * Состояния — как у StudyPipeline: done, active, wait, error, skip.
 */
final class Steps
{
    /**
     * @param list<array{0:string,1:string,2:string}> $steps
     * @param int[] $weights вес шагов в общей полосе (в сумме 100)
     * @param array<int,int|null> $percents процент идущего шага по номеру шага (null — неизвестен)
     * @param string|null $doneText итог, когда всё сделано
     * @param array<int,list<array{label:string,state:string,percent:?int}>> $subs по номеру шага: ход по исследованиям (своя маленькая полоса у каждого, пока шаг идёт)
     */
    public static function summarize(array $steps, array $weights, array $percents, ?string $doneText = null, array $subs = []): array
    {
        $states = array_column($steps, 1);
        $active = array_search('active', $states, true);
        if (in_array('error', $states, true)) {
            $os = 'error';
            $overall = Yii::t('medadmin', 'ошибка — см. причину ниже');
        } elseif (count(array_filter($states, static fn ($s) => $s !== 'done' && $s !== 'skip')) === 0) {
            $os = 'done';
            $overall = $doneText ?? Yii::t('medadmin', 'готово');
        } elseif ($active !== false) {
            $os = 'active';
            $overall = Yii::t('medadmin', 'выполняется: {step}{note}', ['step' => mb_strtolower($steps[$active][0]), 'note' => $steps[$active][2] !== '' ? ' — ' . $steps[$active][2] : '']);
        } else {
            $os = 'wait';
            $i = array_search('wait', $states, true);
            $overall = $i === false ? Yii::t('medadmin', 'ожидает обработки') : Yii::t('medadmin', 'ожидает: {step}{note}', ['step' => mb_strtolower($steps[$i][0]), 'note' => $steps[$i][2] !== '' ? ' (' . $steps[$i][2] . ')' : '']);
        }
        $sum = 0.0;
        foreach ($steps as $i => [, $s]) {
            $f = match ($s) {
                'done', 'skip' => 1.0,
                'active' => isset($percents[$i]) ? min(1.0, max(0.0, $percents[$i] / 100)) : 0.3,
                default => 0.0,
            };
            $sum += ($weights[$i] ?? 0) * $f;
        }
        $current = '';
        foreach (['active', 'wait', 'error'] as $want) {
            foreach ($steps as [$n, $s, $d]) {
                if ($s === $want) {
                    $current = $n . ($d !== '' ? ' — ' . $d : '');
                    break 2;
                }
            }
        }

        $each = []; // процент каждого идущего шага: у каждого своя полоса (выгрузка: одно исследование качается, другое уже сжимается)
        foreach ($steps as $i => [, $s]) {
            if ($s === 'active' && isset($percents[$i])) {
                $each[$i] = (int) $percents[$i];
            }
        }

        return [
            'steps' => $steps, 'percents' => $each, 'subs' => array_filter($subs, static fn (array $l, int $i): bool => count($l) > 1 && ($steps[$i][1] ?? '') === 'active', ARRAY_FILTER_USE_BOTH), 'overall' => $overall, 'overallState' => $os, 'current' => $current,
            'percent' => $os === 'done' ? 100 : (int) min(99, floor($sum)),
            'step' => $active === false ? null : ['name' => $steps[$active][0], 'count' => null, 'percent' => $percents[$active] ?? null, 'index' => $active],
        ];
    }

    /**
     * Итог summarize() — в виде для живых обновлений (как pipeline у исследований, StudyProgress::payload): шаблон рисует его на странице (steps-render.js).
     *
     * @return array{overall:string,state:string,percent:int,waiting:string,steps:list<array{name:string,state:string,note:string}>,current:?array,error:?string}
     */
    public static function payload(array $pipe, ?string $error = null): array
    {
        return [
            'overall' => $pipe['overall'], 'state' => $pipe['overallState'], 'percent' => (int) $pipe['percent'], 'waiting' => (string) $pipe['current'],
            'steps' => array_map(static fn (array $x, int $i): array => ['name' => $x[0], 'state' => $x[1], 'note' => $x[2], 'percent' => $pipe['percents'][$i] ?? null, 'items' => $pipe['subs'][$i] ?? []], $pipe['steps'], array_keys($pipe['steps'])),
            'current' => $pipe['step'] === null ? null : ['name' => $pipe['step']['name'], 'count' => $pipe['step']['count'] ?? null,
                'percent' => $pipe['step']['percent'] === null ? null : (int) $pipe['step']['percent'], 'index' => $pipe['step']['index'] ?? null],
            'error' => $error,
        ];
    }
}
