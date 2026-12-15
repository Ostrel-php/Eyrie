---
title: Cache e runtimes
description: Como o Eyrie armazena suas consultas em cache no php-fpm e no FrankenPHP, incluindo o modo worker.
source_blob: 207aad9cc7ed
---

O Eyrie roda no php-fpm atrás do nginx, no [FrankenPHP][frankenphp] no modo clássico e no FrankenPHP no modo worker. Cada runtime foi verificado com PHP 8.4, 8.5 e 8.6.

## Como uma consulta é armazenada em cache

Traduzir uma closure significa ler e fazer o parsing do seu arquivo-fonte: alguns milissegundos, feito uma única vez por closure. O resultado é guardado em dois níveis:

| Nível | Duração | Usado por |
|---|---|---|
| Memória | O processo | Modo worker, após a primeira requisição |
| Arquivos PHP no diretório de cache | Até o cache ser limpo | php-fpm e modo clássico do FrankenPHP, compartilhados por todos os processos via opcache |

Uma closure é identificada pela sua posição no código-fonte, então nada é analisado de novo depois que o cache está aquecido. Construir uma consulta com quatro closures leva então cerca de 5 µs a partir da memória e 15 µs a partir do cache em arquivos.

## Aquecendo o cache

A primeira requisição que usa uma closure paga pela sua tradução. Para pagá-la no deploy, traduza todas as consultas da aplicação para o cache:

```php
$result = $db->warm([__DIR__.'/src']);   // ['compiled' => 42, 'errors' => []]
```

O bundle Symfony faz isso no `cache:warmup`, e o service provider Laravel no `php artisan optimize`. O aquecimento encontra as closures escritas diretamente em uma consulta (`->where(fn(User $u) => ...)`) cujo parâmetro é tipado com uma entidade. Uma closure guardada antes em uma variável é traduzida na primeira vez que é executada.

As closures que não podem ser traduzidas são reportadas com seu arquivo e sua linha: execute `bin/console eyrie:lint` ou `php artisan eyrie:warm` na CI para encontrá-las antes da produção.

## Desenvolvimento e produção

Por padrão, o Eyrie verifica a data de modificação do arquivo-fonte e traduz uma closure de novo quando o arquivo dela muda. Em produção, desative essa verificação e limpe o diretório de cache a cada deploy:

```php
$db = new Database($pdo, $cacheDirectory, autoReload: false);
```

## Conexões persistentes

No php-fpm, cada requisição abre sua própria conexão com o PostgreSQL: cerca de 5 ms, muitas vezes mais do que as consultas da página. Uma conexão persistente é mantida pelo processo php-fpm para as próximas requisições:

```yaml
# config/packages/eyrie.yaml
eyrie:
    persistent: true
```

No Laravel, defina `EYRIE_PERSISTENT=true`. Sem framework, passe `[\PDO::ATTR_PERSISTENT => true]` ao objeto `PDO` criado na closure recebida por `Database`. O Eyrie redefine a conexão no início de cada requisição e a abre novamente se ela foi perdida.

O PostgreSQL mantém então uma conexão para cada processo php-fpm: seu `max_connections` deve ser maior que o número deles. O modo worker mantém sua conexão de qualquer forma.

## Modo worker

No modo worker, crie o objeto `Database` uma única vez, antes do loop de requisições:

```php
$db = new Database(static fn() => new \PDO($dsn, $user, $password), $cacheDirectory);

while (frankenphp_handle_request(static fn() => handle($db))) {
    gc_collect_cycles();
}
```

O Eyrie não guarda nada ligado a uma requisição: seu cache em memória contém apenas closures traduzidas, e o número delas é limitado pelo seu código-fonte, então a memória permanece estável de uma requisição para a seguinte.

O Eyrie abre a conexão na primeira instrução: criar o objeto `Database` não precisa do banco de dados.

O banco de dados pode fechar a conexão de um worker: uma reinicialização, um timeout, um proxy. Com uma closure que cria a conexão, como acima, o Eyrie a verifica antes de uma instrução que vem após um segundo de inatividade ou um erro, e a abre novamente se ela foi perdida. Nenhuma instrução é executada duas vezes, e uma transação nunca continua em outra conexão: a instrução que perde a conexão lança sua `PDOException`. Um objeto `PDO` passado no lugar da closure nunca é substituído.

O bundle do Symfony e o service provider do Laravel fornecem essa closure. Abra suas transações com `$db->transaction()`, e não no objeto `PDO`, para que o Eyrie saiba delas.

[frankenphp]: https://frankenphp.dev/
