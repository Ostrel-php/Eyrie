---
title: Cache und Laufzeitumgebungen
description: Wie Eyrie seine Abfragen unter php-fpm und FrankenPHP zwischenspeichert, einschließlich des Worker-Modus.
source_blob: 3c23b3a0831a
---

Eyrie läuft unter php-fpm hinter nginx, unter [FrankenPHP][frankenphp] im klassischen Modus und unter FrankenPHP im Worker-Modus. Jede Laufzeitumgebung wurde mit PHP 8.4, 8.5 und 8.6 geprüft.

## Wie eine Abfrage zwischengespeichert wird

Eine Closure zu übersetzen bedeutet, ihre Quelldatei zu lesen und zu parsen: einige Millisekunden, einmal pro Closure. Das Ergebnis wird auf zwei Ebenen aufbewahrt:

| Ebene | Lebensdauer | Verwendet von |
|---|---|---|
| Speicher | Der Prozess | Worker-Modus, nach der ersten Anfrage |
| PHP-Dateien im Cache-Verzeichnis | Bis der Cache geleert wird | php-fpm und klassischer Modus von FrankenPHP, von jedem Prozess über opcache geteilt |

Eine Closure wird über ihre Stelle im Quellcode identifiziert, daher wird nichts erneut geparst, sobald der Cache warm ist. Das Aufbauen einer Abfrage mit vier Closures dauert dann etwa 5 µs aus dem Speicher und 15 µs aus dem Datei-Cache.

## Den Cache aufwärmen

Die erste Anfrage, die eine Closure verwendet, bezahlt deren Übersetzung. Um sie stattdessen beim Deployment zu bezahlen, übersetze jede Abfrage der Anwendung in den Cache:

```php
use Eyrie\Database;

$result = $db->warm([__DIR__.'/src']);   // ['compiled' => 42, 'errors' => []]
```

Das Symfony-Bundle tut das bei `cache:warmup` und der Laravel-Service-Provider bei `php artisan optimize`. Das Aufwärmen findet die Closures, die direkt in einer Abfrage geschrieben sind (`->where(fn(User $u) => ...)`) und deren Parameter mit einer Entität typisiert ist. Eine zuerst in einer Variablen gespeicherte Closure wird übersetzt, wenn sie zum ersten Mal läuft.

Die Closures, die nicht übersetzt werden können, werden mit ihrer Datei und Zeile gemeldet: Führe `bin/console eyrie:lint` oder `php artisan eyrie:warm` in der CI aus, um sie vor der Produktion zu finden. Die [Konfigurationsreferenz](configuration.md#befehle) ordnet diese Befehle jeder Integration zu.

### Ohne Framework

Leere bei jedem Deployment das Cache-Verzeichnis und wärme es dann auf. Ein kleines Skript erledigt beides und beendet sich mit einem Code ungleich null, wenn eine Abfrage nicht übersetzt werden kann, was das Deployment stoppt:

```php
<?php
// bin/warm.php
use Eyrie\Database;

require dirname(__DIR__).'/vendor/autoload.php';

$cacheDir = dirname(__DIR__).'/var/eyrie';

// the translated closures of the previous version
array_map(unlink(...), glob($cacheDir.'/*.php') ?: []);

// the closure is not called: warming up does not need the database
$db = new Database(static fn (): \PDO => throw new \LogicException('Not needed to warm up'), $cacheDir, autoReload: false, driver: 'pgsql');

$result = $db->warm([dirname(__DIR__).'/src']);
foreach ($result['errors'] as $error) {
    fwrite(\STDERR, $error."\n");
}
echo $result['compiled']." query closure(s) translated\n";

exit([] === $result['errors'] ? 0 : 1);
```

```bash
php bin/warm.php
```

Gib denselben `driver` wie die Anwendung an: Das in den Cache geschriebene SQL hängt davon ab. Führe das Skript als der Benutzer aus, der PHP ausführt, oder mache das Cache-Verzeichnis für ihn beschreibbar.

## Entwicklung und Produktion

Standardmäßig prüft Eyrie das Änderungsdatum der Quelldatei und übersetzt eine Closure erneut, wenn sich ihre Datei ändert. Deaktiviere diese Prüfung in der Produktion und leere das Cache-Verzeichnis bei jedem Deployment:

```php
$db = new Database($pdo, $cacheDirectory, autoReload: false);
```

Mit `autoReload: false` behält eine Closure, deren Datei sich geändert hat, ihre vorherige Übersetzung, bis der Cache geleert wird. Das Symfony-Bundle folgt `kernel.debug` und der Laravel-Service-Provider `APP_DEBUG`.

## Persistente Verbindungen

Unter php-fpm öffnet jede Anfrage ihre eigene Verbindung zu PostgreSQL: etwa 5 ms, oft mehr als die Abfragen der Seite. Eine persistente Verbindung wird vom php-fpm-Prozess für seine nächsten Anfragen behalten:

```yaml
# config/packages/eyrie.yaml
eyrie:
    persistent: true
```

Setze in Laravel `EYRIE_PERSISTENT=true`. Ohne Framework übergibst du `[\PDO::ATTR_PERSISTENT => true]` an das `PDO`-Objekt, das in der von `Database` erhaltenen Closure erstellt wird:

```php
$db = new Database(
    static fn (): \PDO => \PDO::connect('pgsql:host=db;dbname=app', 'app', 'secret', [\PDO::ATTR_PERSISTENT => true]),
    $cacheDirectory,
    autoReload: false,
);
```

Eine persistente Verbindung kann noch den Zustand der vorherigen Anfrage enthalten. Eyrie bereitet sie jedes Mal vor, wenn seine Closure eine Verbindung zurückgibt, was bei der ersten Anweisung jedes `Database`-Objekts geschieht, unter php-fpm also einmal pro Anfrage:

- **PostgreSQL:** `DISCARD ALL`, wenn die Verbindung persistent ist. Es entfernt die temporären Tabellen, die vorbereiteten Anweisungen, die Sitzungseinstellungen und die Advisory Locks der vorherigen Anfrage.
- **MySQL und MariaDB:** Die Sitzungseinstellungen von Eyrie werden erneut gesetzt (SQL-Modus, Zeitzone UTC, Kollation). Die temporären Tabellen und die Benutzervariablen der vorherigen Anfrage bleiben erhalten.
- **SQLite:** Die Fremdschlüssel werden aktiviert, und die PHP-Funktionen von Eyrie werden registriert.

Schlägt die Vorbereitung der Verbindung mit einer `\PDOException` fehl, etwa bei einer vom Server geschlossenen persistenten Verbindung, ruft Eyrie die Closure noch einmal auf und bereitet die neue Verbindung vor. Eine als `PDO`-Objekt statt als Closure übergebene Verbindung wird einmal im Konstruktor vorbereitet, ohne `DISCARD ALL`.

PostgreSQL hält dann eine Verbindung für jeden php-fpm-Prozess: Sein `max_connections` muss höher sein als deren Anzahl. Der Worker-Modus behält seine Verbindung ohnehin.

## Worker-Modus

Erstelle im Worker-Modus das `Database`-Objekt einmal, vor der Anfrageschleife:

```php
use Eyrie\Database;

// pgsql by default: add driver: 'mysql', 'mariadb' or 'sqlite' for the other databases. A closure that opens a connection
// of another driver throws Eyrie\Exception\LogicException at the first statement.
$db = new Database(static fn() => new \PDO($dsn, $user, $password), $cacheDirectory, autoReload: false);

while (frankenphp_handle_request(static fn() => handle($db))) {
    gc_collect_cycles();
}
```

Eyrie behält nichts, was an eine Anfrage gebunden ist: Sein Speicher-Cache enthält nur übersetzte Closures, und ihre Anzahl ist durch deinen Quellcode begrenzt, daher bleibt der Speicherverbrauch von einer Anfrage zur nächsten stabil.

Eyrie öffnet die Verbindung für die erste Anweisung: Das Erstellen des `Database`-Objekts benötigt die Datenbank nicht.

Die Datenbank kann die Verbindung eines Workers schließen: ein Neustart, ein Timeout, ein Proxy. Mit einer Closure, die die Verbindung erstellt, wie oben, prüft Eyrie sie vor einer Anweisung, die auf eine Sekunde Inaktivität oder einen Fehler folgt, und öffnet sie erneut, wenn sie verloren ist. Keine Anweisung wird zweimal ausgeführt, und eine Transaktion wird nie auf einer anderen Verbindung fortgesetzt: Die Anweisung, die ihre Verbindung verliert, löst ihre `PDOException` aus. Ein statt der Closure übergebenes `PDO`-Objekt wird nie ersetzt.

Im Detail wird vor einer Anweisung, die außerhalb einer von Eyrie geöffneten Transaktion läuft, die Verbindung mit `SELECT 1` geprüft, wenn die vorherige Anweisung fehlgeschlagen ist oder wenn seit mehr als einer Sekunde keine Anweisung lief und keine Transaktion auf der Verbindung offen ist. Schlägt die Prüfung fehl, wird die Closure erneut aufgerufen und die neue Verbindung wie in [Persistente Verbindungen](#persistente-verbindungen) beschrieben vorbereitet. Innerhalb von `$db->transaction()` wird die Verbindung nie geprüft oder ersetzt.

Das Symfony-Bundle und der Laravel-Service-Provider übergeben eine solche Closure. Öffne deine Transaktionen mit `$db->transaction()`, nicht auf dem `PDO`-Objekt, damit Eyrie von ihnen weiß.

[frankenphp]: https://frankenphp.dev/
