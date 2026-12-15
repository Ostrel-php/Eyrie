---
title: Cache und Laufzeitumgebungen
description: Wie Eyrie seine Abfragen unter php-fpm und FrankenPHP zwischenspeichert, einschließlich Worker-Modus.
source_blob: 13c434dccae0
---

Eyrie läuft mit php-fpm hinter nginx, mit [FrankenPHP][frankenphp] im klassischen Modus und mit FrankenPHP im Worker-Modus. Jede Laufzeitumgebung wurde mit PHP 8.4, 8.5 und 8.6 geprüft.

## Wie eine Abfrage zwischengespeichert wird

Eine Closure zu übersetzen bedeutet, ihre Quelldatei zu lesen und zu parsen: einige Millisekunden, einmal pro Closure. Das Ergebnis wird auf zwei Ebenen vorgehalten:

| Ebene | Lebensdauer | Verwendet von |
|---|---|---|
| Speicher | Der Prozess | Worker-Modus, nach der ersten Anfrage |
| PHP-Dateien im Cache-Verzeichnis | Bis der Cache geleert wird | php-fpm und dem klassischen Modus von FrankenPHP, über opcache von allen Prozessen gemeinsam genutzt |

Eine Closure wird über ihre Position im Quellcode identifiziert, sodass bei warmem Cache nichts erneut geparst wird. Eine Abfrage mit vier Closures aufzubauen dauert dann etwa 5 µs aus dem Speicher und 15 µs aus dem Datei-Cache.

## Den Cache aufwärmen

Die erste Anfrage, die eine Closure verwendet, bezahlt für ihre Übersetzung. Um stattdessen beim Deployment dafür zu bezahlen, übersetze jede Abfrage der Anwendung in den Cache:

```php
$result = $db->warm([__DIR__.'/src']);   // ['compiled' => 42, 'errors' => []]
```

Das Symfony-Bundle tut dies bei `cache:warmup` und der Laravel-Service-Provider bei `php artisan optimize`. Das Aufwärmen findet die Closures, die direkt in einer Abfrage stehen (`->where(fn(User $u) => ...)`) und deren Parameter mit einer Entität typisiert ist. Eine zuerst in einer Variablen gespeicherte Closure wird bei ihrer ersten Ausführung übersetzt.

Die Closures, die nicht übersetzt werden können, werden mit ihrer Datei und Zeile gemeldet: Führe `bin/console eyrie:lint` oder `php artisan eyrie:warm` in der CI aus, um sie vor der Produktion zu finden.

## Entwicklung und Produktion

Standardmäßig prüft Eyrie das Änderungsdatum der Quelldatei und übersetzt eine Closure erneut, wenn sich ihre Datei ändert. Deaktiviere diese Prüfung in Produktion und leere das Cache-Verzeichnis bei jedem Deployment:

```php
$db = new Database($pdo, $cacheDirectory, autoReload: false);
```

## Worker-Modus

Erstelle im Worker-Modus das `Database`-Objekt einmal, vor der Anfrageschleife:

```php
$db = new Database(static fn() => new \PDO($dsn, $user, $password), $cacheDirectory);

while (frankenphp_handle_request(static fn() => handle($db))) {
    gc_collect_cycles();
}
```

Eyrie behält nichts, was an eine Anfrage gebunden ist: Sein Speicher-Cache enthält nur übersetzte Closures, deren Anzahl durch deinen Quellcode begrenzt ist, sodass der Speicherverbrauch von einer Anfrage zur nächsten stabil bleibt.

Eyrie öffnet die Verbindung mit der ersten Anweisung: Um das `Database`-Objekt zu erstellen, wird die Datenbank nicht benötigt.

Die Datenbank kann die Verbindung eines Workers schließen: durch einen Neustart, ein Timeout oder einen Proxy. Mit einer Closure, die die Verbindung erstellt, wie oben, prüft Eyrie sie vor einer Anweisung, die auf eine Sekunde Inaktivität oder einen Fehler folgt, und öffnet sie erneut, wenn sie verloren ist. Keine Anweisung wird zweimal ausgeführt, und eine Transaktion wird nie auf einer anderen Verbindung fortgesetzt: Die Anweisung, die ihre Verbindung verliert, wirft ihre `PDOException`. Ein `PDO`-Objekt, das anstelle der Closure übergeben wird, wird nie ersetzt.

Das Symfony-Bundle und der Laravel-Service-Provider übergeben eine solche Closure. Öffne deine Transaktionen mit `$db->transaction()` und nicht auf dem `PDO`-Objekt, damit Eyrie davon weiß.

[frankenphp]: https://frankenphp.dev/
