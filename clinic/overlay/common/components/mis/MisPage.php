<?php

declare(strict_types=1);

namespace common\components\mis;

/** Страница ответа источника: карточки, курсор для следующей страницы и число «сырых» строк (до склейки дублей). */
final class MisPage
{
    /** @var PatientRecord[] */
    public $records;
    /** @var array|null ['dlc' => string, 'id' => string] — последняя прочитанная строка; null, если строк не было */
    public $cursor;
    /** @var int */
    public $rawCount;
    /** @var string[] строки, которые не удалось разобрать (пропущены, остальные импортируются) */
    public $errors;

    public function __construct(array $records, ?array $cursor, int $rawCount, array $errors = [])
    {
        $this->errors = $errors;
        $this->records = $records;
        $this->cursor = $cursor;
        $this->rawCount = $rawCount;
    }
}
