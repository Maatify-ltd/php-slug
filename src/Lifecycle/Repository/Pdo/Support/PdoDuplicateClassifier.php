<?php

declare(strict_types=1);

namespace Maatify\Slug\Lifecycle\Repository\Pdo\Support;

use PDOException;

/** Classifies PDO duplicate-key errors without changing the original exception. */
final class PdoDuplicateClassifier
{
    /**
     * Duplicate-key message texts of the MySQL and MariaDB servers.
     *
     * Each entry holds the text before the duplicated value, between the value and the
     * key name, and after the key name. The texts come from `ER_DUP_ENTRY_WITH_KEY_NAME`
     * in server sources examined from MySQL 8.0.16 to 9.5.0 and MariaDB 10.6.0 to 12.3.2.
     *
     * @var list<array{0: non-empty-string, 1: non-empty-string, 2: non-empty-string}>
     */
    private const MESSAGES = [
        ["Duplicate entry '", "' for key '", "'"],
        ["重复条目'", "'键'", "'"],
        ["Zvojený klíč '", "' (číslo klíče '", "')"],
        ["Ens værdier '", "' for indeks '", "'"],
        ["Dubbele ingang '", "' voor zoeksleutel '", "'"],
        ["Kattuv väärtus '", "' võtmele '", "'"],
        ["Duplicata du champ '", "' pour la clef '", "'"],
        ["დუბლირებული ჩანაწერი '", "' გასაღებისთვის '", "'"],
        ["Doppelter Eintrag '", "' für Schlüssel '", "'"],
        ["Διπλή εγγραφή '", "' για το κλειδί '", "'"],
        ["Duplikalt bejegyzes '", "' a '", "' kulcs szerint."],
        ["Duplikalt bejegyzes '", "' a '", "' kulcs szerint"],
        ["Valore duplicato '", "' per la chiave '", "'"],
        ["'", "' は索引 '", "' で重複しています。"],
        ["중복된 입력 값 '", "': key '", "'"],
        ["Like verdier '", "' for nøkkel '", "'"],
        ["Like verdiar '", "' for nykkel '", "'"],
        ["Powtórzone wystąpienie '", "' dla klucza '", "'"],
        ["Entrada '", "' duplicada para a chave '", "'"],
        ["Cimpul '", "' e duplicat pentru cheia '", "'"],
        ["Дублирующаяся запись '", "' по ключу '", "'"],
        ["Dupliran unos '", "' za ključ '", "'"],
        ["Opakovaný kľúč '", "' (číslo kľúča '", "')"],
        ["Entrada duplicada '", "' para la clave '", "'"],
        ["Ingizo rudufu '", "' kwa ufunguo wa '", "'"],
        ["Dublett '", "' för nyckel '", "'"],
        ["Дублюючий запис '", "' для ключа '", "'"],
    ];

    /**
     * Start of the Swahili message on MariaDB servers with a defective translation.
     *
     * Those servers print the duplicated value where the key name belongs.
     */
    private const MESSAGE_WITHOUT_KEY = "Ingizo rudufu '%-.64T'";

    /**
     * Reports whether the exception is a duplicate-key error for exactly the given unique key.
     *
     * The driver error number must be 1062, as an integer or a numeric string, and the
     * whole message must have the structure of a known MySQL or MariaDB message. Its key
     * position must hold the constraint name, alone or qualified by the given table.
     * Because the key position is anchored to the end of the message, text inside the
     * duplicated value cannot select a key. For an unknown message, another key, or
     * another table, this returns false and the caller keeps the original exception.
     *
     * @param string $table Package table that owns the constraint.
     * @param string $constraint Unique key expected to reject the row.
     */
    public static function matches(PDOException $exception, string $table, string $constraint): bool
    {
        $errorInfo = $exception->errorInfo;
        if (! is_array($errorInfo) || ! array_key_exists(1, $errorInfo)) {
            return false;
        }
        $errorNumber = $errorInfo[1];
        if ($errorNumber !== 1062 && $errorNumber !== '1062') {
            return false;
        }

        $detail = $errorInfo[2] ?? null;
        if (! is_string($detail) || str_starts_with($detail, self::MESSAGE_WITHOUT_KEY)) {
            return false;
        }

        foreach (self::MESSAGES as [$beforeValue, $beforeKey, $afterKey]) {
            if (! str_starts_with($detail, $beforeValue)) {
                continue;
            }
            $remainder = substr($detail, strlen($beforeValue));
            foreach ([$constraint, $table . '.' . $constraint] as $key) {
                if (str_ends_with($remainder, $beforeKey . $key . $afterKey)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function __construct() {}
}
