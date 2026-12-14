---
title: Cache und Laufzeitumgebungen
description: Wie Eyrie seine Abfragen unter php-fpm und FrankenPHP zwischenspeichert, einschließlich Worker-Modus.
source_blob: d96d8dbda26d
---

Eyrie läuft mit php-fpm hinter nginx, mit [FrankenPHP][frankenphp] im klassischen Modus und mit FrankenPHP im Worker-Modus. Jede Laufzeitumgebung wurde mit PHP 8.4, 8.5 und 8.6 geprüft.

## Wie eine Abfrage zwischengespeichert wird

Eine Closure zu übersetzen bedeutet, ihre Quelldatei zu lesen und zu parsen: einige Millisekunden, einmal pro Closure. Das Ergebnis wird auf zwei Ebenen vorgehalten:

| Ebene | Lebensdauer | Verwendet von |
|---|---|---|
| Speicher | Der Prozess | Worker-Modus, nach der ersten Anfrage |
| PHP-Dateien im Cache-Verzeichnis | Bis der Cache geleert wird | php-fpm und dem klassischen Modus von FrankenPHP, über opcache von allen Prozessen gemeinsam genutzt |

Eine Closure wird über ihre Position im Quellcode identifiziert, sodass bei warmem Cache nichts erneut geparst wird. Eine Abfrage mit vier Closures aufzubauen dauert dann etwa 5 µs aus dem Speicher und 15 µs aus dem Datei-Cache.

## Entwicklung und Produktion

Standardmäßig prüft Eyrie das Änderungsdatum der Quelldatei und übersetzt eine Closure erneut, wenn sich ihre Datei ändert. Deaktiviere diese Prüfung in Produktion und leere das Cache-Verzeichnis bei jedem Deployment:

```php
$db = new Database($pdo, $cacheDirectory, autoReload: false);
```

## Worker-Modus

Erstelle im Worker-Modus das `Database`-Objekt einmal, vor der Anfrageschleife:

```php
$db = new Database($pdo, $cacheDirectory);

while (frankenphp_handle_request(static fn() => handle($db))) {
    gc_collect_cycles();
}
```

Eyrie behält nichts, was an eine Anfrage gebunden ist: Sein Speicher-Cache enthält nur übersetzte Closures, deren Anzahl durch deinen Quellcode begrenzt ist, sodass der Speicherverbrauch von einer Anfrage zur nächsten stabil bleibt.

[frankenphp]: https://frankenphp.dev/
