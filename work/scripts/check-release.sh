set -e
cd /tmp && rm -rf app011 && export COMPOSER_HOME=/tmp/composer-home
composer create-project symfony/skeleton app011 --no-interaction --quiet
cd app011 && composer require ostrel-php/eyrie:^0.11 --no-interaction --quiet
composer show ostrel-php/eyrie | grep versions
grep -q EyrieBundle config/bundles.php || sed -i "s/^];/    Eyrie\\\\Bridge\\\\Symfony\\\\EyrieBundle::class => ['all' => true],\n];/" config/bundles.php
mkdir -p src/Entity src/Controller database
cat > src/Entity/Customer.php <<'P'
<?php
namespace App\Entity;
use Eyrie\Mapping\{Column, Entity, Generated, Trigger, Unique};
#[Entity(table: 'customers')]
#[Trigger(before: ['insert', 'update'], function: 'set_initials')]
final class Customer
{
    public private(set) int $id;
    #[Generated] public private(set) string $initials;
    public function __construct(public string $name, #[Unique, Column(type: 'VARCHAR(100)')] public string $email, public \DateTimeImmutable $since) {}
}
P
echo "SET NEW.initials = UPPER(LEFT(NEW.name, 2))" > database/set_initials.sql
cat > src/Controller/HomeController.php <<'P'
<?php
namespace App\Controller;
use App\Entity\Customer; use Eyrie\Database; use Symfony\Component\HttpFoundation\JsonResponse; use Symfony\Component\Routing\Attribute\Route;
final class HomeController
{
    #[Route('/{name}')]
    public function __invoke(Database $db, string $name): JsonResponse
    {
        $db->insert($c = new Customer($name, uniqid().'@example.com', new \DateTimeImmutable('2026-07-01 12:00')));
        return new JsonResponse([$c->initials, $db->from(Customer::class)->where(fn(Customer $c) => strtolower($c->name) === 'ada' && $c->since->format('Y-m') === '2026-07')->count(),
            $db->from(Customer::class)->where(fn(Customer $c) => $c->name === 'ada')->count()]);
    }
}
P
cat > run.php <<'P'
<?php
require 'vendor/autoload.php';
(new Symfony\Component\Dotenv\Dotenv())->bootEnv(__DIR__.'/.env');
$k = new App\Kernel($_SERVER['APP_ENV'], (bool) $_SERVER['APP_DEBUG']);
foreach (['/Ada', '/ada'] as $u) { echo $k->handle(Symfony\Component\HttpFoundation\Request::create($u))->getContent(), "\n"; }
P
for url in 'mysql://root:eyrie@mysql:3306/app011?serverVersion=8.4.13&charset=utf8mb4' 'mysql://root:eyrie@mariadb:3306/app011?serverVersion=11.8.10-MariaDB&charset=utf8mb4'; do
  host=$(echo $url | sed 's/.*@\([a-z]*\):.*/\1/'); echo "== $host"
  php -r '$p = new PDO("mysql:host='$host'", "root", "eyrie"); $p->exec("DROP DATABASE IF EXISTS app011"); $p->exec("CREATE DATABASE app011");'
  rm -rf migrations var/cache; export DATABASE_URL="$url" APP_ENV=prod APP_DEBUG=0
  bin/console cache:clear --quiet; bin/console eyrie:migrations:generate init | tail -3; bin/console eyrie:migrations:run | tail -3; bin/console eyrie:schema:check | tail -3; php run.php
done
