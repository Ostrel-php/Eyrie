---
title: Cache e runtimes
description: Como o Eyrie armazena suas consultas em cache no php-fpm e no FrankenPHP, incluindo o modo worker.
source_blob: 3c23b3a0831a
---

O Eyrie roda no php-fpm atrás do nginx, no [FrankenPHP][frankenphp] no modo clássico e no FrankenPHP no modo worker. Cada runtime foi verificado com PHP 8.4, 8.5 e 8.6.

## Como uma consulta é armazenada em cache

Traduzir uma closure significa ler e analisar o seu arquivo-fonte: alguns milissegundos, feito uma única vez por closure. O resultado é guardado em dois níveis:

| Nível | Duração | Usado por |
|---|---|---|
| Memória | O processo | Modo worker, após a primeira requisição |
| Arquivos PHP no diretório de cache | Até o cache ser limpo | php-fpm e modo clássico do FrankenPHP, compartilhados por todos os processos através do opcache |

Uma closure é identificada pelo seu lugar no código-fonte, então nada é analisado de novo depois que o cache está aquecido. Construir uma consulta com quatro closures leva então cerca de 5 µs a partir da memória e 15 µs a partir do cache em arquivos.

## Aquecendo o cache

A primeira requisição que usa uma closure paga pela sua tradução. Para pagá-la na implantação, traduza todas as consultas da aplicação para o cache:

```php
use Eyrie\Database;

$result = $db->warm([__DIR__.'/src']);   // ['compiled' => 42, 'errors' => []]
```

O bundle Symfony faz isso no `cache:warmup`, e o service provider Laravel no `php artisan optimize`. O aquecimento encontra as closures escritas diretamente em uma consulta (`->where(fn(User $u) => ...)`) cujo parâmetro é tipado com uma entidade. Uma closure guardada antes em uma variável é traduzida na primeira vez que é executada.

As closures que não podem ser traduzidas são apontadas com seu arquivo e sua linha: execute `bin/console eyrie:lint` ou `php artisan eyrie:warm` na CI para encontrá-las antes da produção. A [referência de configuração](configuration.md#comandos) faz a correspondência desses comandos para cada integração.

### Sem framework

A cada implantação, limpe o diretório de cache e, em seguida, aqueça-o. Um pequeno script faz as duas coisas, e termina com um código diferente de zero quando uma consulta não pode ser traduzida, o que interrompe a implantação:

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

Informe o mesmo `driver` que a aplicação: o SQL escrito no cache depende dele. Execute o script com o usuário que executa o PHP, ou torne o diretório de cache gravável por ele.

## Desenvolvimento e produção

Por padrão, o Eyrie verifica a data de modificação do arquivo-fonte e traduz uma closure novamente quando o arquivo dela muda. Em produção, desative essa verificação e limpe o diretório de cache a cada implantação:

```php
$db = new Database($pdo, $cacheDirectory, autoReload: false);
```

Com `autoReload: false`, uma closure cujo arquivo mudou mantém sua tradução anterior até que o cache seja limpo. O bundle Symfony segue `kernel.debug`, e o service provider Laravel `APP_DEBUG`.

## Conexões persistentes

No php-fpm, cada requisição abre sua própria conexão com o PostgreSQL: cerca de 5 ms, muitas vezes mais do que as consultas da página. Uma conexão persistente é mantida pelo processo php-fpm para as próximas requisições dele:

```yaml
# config/packages/eyrie.yaml
eyrie:
    persistent: true
```

No Laravel, defina `EYRIE_PERSISTENT=true`. Sem framework, passe `[\PDO::ATTR_PERSISTENT => true]` ao objeto `PDO` criado na closure recebida por `Database`:

```php
$db = new Database(
    static fn (): \PDO => \PDO::connect('pgsql:host=db;dbname=app', 'app', 'secret', [\PDO::ATTR_PERSISTENT => true]),
    $cacheDirectory,
    autoReload: false,
);
```

Uma conexão persistente ainda pode conter o estado da requisição anterior. O Eyrie a prepara cada vez que sua closure retorna uma conexão, o que acontece na primeira instrução de cada objeto `Database`, ou seja, uma vez por requisição no php-fpm:

- **PostgreSQL:** `DISCARD ALL`, quando a conexão é persistente. Ele remove as tabelas temporárias, as instruções preparadas, as configurações da sessão e os advisory locks da requisição anterior.
- **MySQL e MariaDB:** as configurações de sessão do Eyrie são definidas novamente (modo SQL, fuso horário UTC, collation). As tabelas temporárias e as variáveis de usuário da requisição anterior são mantidas.
- **SQLite:** as chaves estrangeiras são ativadas, e as funções PHP do Eyrie são registradas.

Se a preparação da conexão falhar com uma `\PDOException`, como acontece com uma conexão persistente fechada pelo servidor, o Eyrie chama a closure mais uma vez e prepara a nova conexão. Uma conexão passada como objeto `PDO`, em vez de uma closure, é preparada uma única vez no construtor, sem `DISCARD ALL`.

O PostgreSQL mantém então uma conexão para cada processo php-fpm: seu `max_connections` deve ser maior que o número deles. O modo worker mantém sua conexão de qualquer forma.

## Modo worker

No modo worker, crie o objeto `Database` uma única vez, antes do laço de requisições:

```php
use Eyrie\Database;

// pgsql by default: add driver: 'mysql', 'mariadb' or 'sqlite' for the other databases. A closure that opens a connection
// of another driver throws Eyrie\Exception\LogicException at the first statement.
$db = new Database(static fn() => new \PDO($dsn, $user, $password), $cacheDirectory, autoReload: false);

while (frankenphp_handle_request(static fn() => handle($db))) {
    gc_collect_cycles();
}
```

O Eyrie não guarda nada ligado a uma requisição: seu cache em memória contém apenas closures traduzidas, e o número delas é limitado pelo seu código-fonte, então a memória permanece estável de uma requisição para a seguinte.

O Eyrie abre a conexão na primeira instrução: criar o objeto `Database` não precisa do banco de dados.

O banco de dados pode fechar a conexão de um worker: uma reinicialização, um timeout, um proxy. Com uma closure que cria a conexão, como acima, o Eyrie a verifica antes de uma instrução que vem após um segundo de inatividade ou um erro, e a abre novamente quando ela foi perdida. Nenhuma instrução é executada duas vezes, e uma transação nunca continua em outra conexão: a instrução que perde a conexão lança sua `PDOException`. Um objeto `PDO` passado no lugar da closure nunca é substituído.

Em detalhe, antes de uma instrução executada fora de uma transação aberta pelo Eyrie, a conexão é verificada com `SELECT 1` quando a instrução anterior falhou, ou quando nenhuma instrução foi executada por mais de um segundo e nenhuma transação está aberta na conexão. Se a verificação falhar, a closure é chamada novamente e a nova conexão é preparada como descrito em [Conexões persistentes](#conexões-persistentes). Dentro de `$db->transaction()`, a conexão nunca é verificada nem substituída.

O bundle Symfony e o service provider Laravel fornecem essa closure. Abra suas transações com `$db->transaction()`, e não no objeto `PDO`, para que o Eyrie saiba delas.

[frankenphp]: https://frankenphp.dev/
