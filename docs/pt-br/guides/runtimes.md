---
title: Cache e runtimes
description: Como o Eyrie armazena suas consultas em cache no php-fpm e no FrankenPHP, incluindo o modo worker.
source_blob: d96d8dbda26d
---

O Eyrie roda no php-fpm atrás do nginx, no [FrankenPHP][frankenphp] no modo clássico e no FrankenPHP no modo worker. Cada runtime foi verificado com PHP 8.4, 8.5 e 8.6.

## Como uma consulta é armazenada em cache

Traduzir uma closure significa ler e fazer o parsing do seu arquivo-fonte: alguns milissegundos, feito uma única vez por closure. O resultado é guardado em dois níveis:

| Nível | Duração | Usado por |
|---|---|---|
| Memória | O processo | Modo worker, após a primeira requisição |
| Arquivos PHP no diretório de cache | Até o cache ser limpo | php-fpm e modo clássico do FrankenPHP, compartilhados por todos os processos via opcache |

Uma closure é identificada pela sua posição no código-fonte, então nada é analisado de novo depois que o cache está aquecido. Construir uma consulta com quatro closures leva então cerca de 5 µs a partir da memória e 15 µs a partir do cache em arquivos.

## Desenvolvimento e produção

Por padrão, o Eyrie verifica a data de modificação do arquivo-fonte e traduz uma closure de novo quando o arquivo dela muda. Em produção, desative essa verificação e limpe o diretório de cache a cada deploy:

```php
$db = new Database($pdo, $cacheDirectory, autoReload: false);
```

## Modo worker

No modo worker, crie o objeto `Database` uma única vez, antes do loop de requisições:

```php
$db = new Database($pdo, $cacheDirectory);

while (frankenphp_handle_request(static fn() => handle($db))) {
    gc_collect_cycles();
}
```

O Eyrie não guarda nada ligado a uma requisição: seu cache em memória contém apenas closures traduzidas, e o número delas é limitado pelo seu código-fonte, então a memória permanece estável de uma requisição para a seguinte.

[frankenphp]: https://frankenphp.dev/
