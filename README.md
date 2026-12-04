# Sybase ORM

[![CI](https://github.com/shedeza/sybase-orm/actions/workflows/ci.yml/badge.svg)](https://github.com/shedeza/sybase-orm/actions/workflows/ci.yml)
[![PHP 8.1+](https://img.shields.io/badge/PHP-8.1%2B-blue.svg)](https://www.php.net/)
[![Licencia MIT](https://img.shields.io/badge/licencia-MIT-green.svg)](LICENSE)
[![Estado](https://img.shields.io/badge/estado-estable-brightgreen.svg)](#)

ORM puro en PHP para **Sybase ASE**, independiente de framework. Soporta mapeo de entidades con atributos PHP 8.1, consultas OQL, QueryBuilder, relaciones, herencia, caché de dos niveles, migraciones y más.

> **Estado:** Este proyecto es **estable** y apto para uso en producción. Reporta cualquier problema en [Issues](https://github.com/shedeza/sybase-orm/issues).

## Características

- Mapeo de entidades con atributos nativos de PHP 8.1 (sin XML ni YAML)
- Patrón Data Mapper con Unit of Work e Identity Map
- Llaves primarias compuestas y naturales (`#[Id]` múltiple, búsqueda por array asociativo)
- Lenguaje de consultas OQL y QueryBuilder fluido con estado inmutable e inspección (`getLimit()`, `getOffset()`)
- Relaciones ManyToOne, OneToMany, OneToOne, ManyToMany con lazy/eager loading
- Herencia de entidades completa (TPH con discriminador automático, resolución polimórfica y filtrado en repositorios, TPT, TPC)
- Proxies con lazy loading e intercepción de métodos de jerarquías de herencia
- Caché de dos niveles (memoria + Valkey) con recuperación de circuito (circuit-breaker)
- Sistema de migraciones integrado con deduplicación de tablas compartidas en TPH y columnas de subtipos
- Preprocesamiento seguro de parámetros SQL con soporte completo de comillas dobles y secuencias de escape
- Soft delete declarativo
- Hooks de ciclo de vida (PrePersist, PostPersist, PreUpdate, etc.)
- Value Objects embebibles
- Conexiones múltiples con EntityManagerRegistry
- Soporte para conexiones de solo lectura
- CLI de migraciones (`bin/sybase-orm`)
- Timestamps automáticos (`#[Timestamps]`)
- Paginación con metadatos (`paginate()`)
- Query Scopes globales (`#[GlobalScope]`)
- Subqueries en QueryBuilder (`whereIn`, `whereNotIn`, `whereExists`)
- BETWEEN, NOT BETWEEN, IS NULL, LIKE, NOT LIKE en OQL y QueryBuilder
- Funciones SQL built-in (UPPER, LOWER, COALESCE, LEN, DATEADD, etc.)
- UNION / UNION ALL entre queries
- Todos los JOINs: INNER, LEFT, RIGHT, CROSS, FULL OUTER
- Serialización (`toArray()`/`toJson()`)
- Mass assignment protection (`fill()`/`forceFill()`)
- Batch processing para grandes datasets
- Native SQL mapping (`createNativeQuery()`)
- Entity listeners externos (`#[EntityListener]`)
- Read-only entities (`#[Immutable]`)
- Cache regions por entidad (`#[CacheRegion]`)
- Model factories para testing (`EntityFactory`)
- Sistema de instrumentación/profiling
- Query Explain Plan (SHOWPLAN)
- Metadata introspection
- Optimistic locking (`#[Version]`)
- Pessimistic locking (HOLDLOCK/UPDLOCK vía `LockMode`)
- Connection pooling para workers long-running
- Partial entity loading (cargar solo columnas específicas)
- Result Set Mapping para Native SQL multi-entidad
- Audit trail automático (`#[Auditable]`)
- **Data Fixtures & Seeders** (`FixtureInterface`) integrados con consola
- **Criteria API** (Patrón Specification) para consultas orientadas a objetos
- **Reverse Engineering (Scaffolding)**: Generación automática de entidades desde BD
- Validación pre-persist (length, NOT NULL, precision)
- `#[UniqueEntity]` — validación de unicidad antes de INSERT (incluyendo llaves compuestas)
- `#[Index]`, `#[Check]`, `#[UniqueConstraint]` — DDL constraints
- `#[Column(default: value)]` — valores por defecto
- `#[JoinColumn(onDelete: 'CASCADE')]` — FK referential actions

## Requisitos del sistema

- PHP 8.1 o superior
- Extensión `ext-pdo_dblib`
- Servidor Sybase ASE

## Instalación

```bash
composer require shedeza/sybase-orm
```

## Configuración rápida

### Configuración por array

```php
use SybaseORM\ORM\OrmFactory;

$em = OrmFactory::create([
    'connection' => [
        'host'     => '192.168.1.100',
        'port'     => 5000,
        'dbname'   => 'mi_base',
        'username' => 'sa',
        'password' => 'secret',
        'charset'  => 'UTF-8',
    ],
    'entity_directories' => [__DIR__ . '/src/Entity'],
]);
```

### Configuración por URL DSN

```php
use SybaseORM\ORM\OrmFactory;

$em = OrmFactory::createFromUrl(
    'sybase://sa:secret@192.168.1.100:5000/mi_base?charset=UTF-8',
    entityDirectories: [__DIR__ . '/src/Entity'],
);
```

Los caracteres especiales en la contraseña deben codificarse con URL encoding (por ejemplo, `p@ss` → `p%40ss`).

## Uso básico

### Persistir una entidad

```php
$usuario = new Usuario();
$usuario->nombre = 'Juan';
$usuario->email = 'juan@example.com';

$em->persist($usuario);
$em->flush();
```

### Buscar por ID

```php
$usuario = $em->find(Usuario::class, 1);
```

### Consultar con OQL

```php
$usuarios = $em->query(
    'SELECT u FROM Usuario u WHERE u.activo = :activo',
    ['activo' => true]
);
```

### QueryBuilder

```php
$usuarios = $em->createQueryBuilder(Usuario::class)
    ->where('e.activo = :activo')
    ->andWhere('e.creadoEn > :fecha')
    ->setParameter('activo', true)
    ->setParameter('fecha', new \DateTime('-30 days'))
    ->orderBy('e.nombre', 'ASC')
    ->setMaxResults(10)
    ->getResult();
```

### Transacciones

```php
$em->transactional(function () use ($em) {
    $cuenta1 = $em->find(Cuenta::class, 1);
    $cuenta2 = $em->find(Cuenta::class, 2);

    $cuenta1->saldo -= 500;
    $cuenta2->saldo += 500;

    $em->flush();
});
```

Para manejo manual de transacciones:

```php
$em->beginTransaction();
try {
    $em->persist($entidad);
    $em->flush();
    $em->commit();
} catch (\Throwable $e) {
    $em->rollback();
    throw $e;
}
```

### Eliminar una entidad

```php
$em->remove($usuario);
$em->flush();
```

## Mapeo de entidades

```php
use SybaseORM\Attribute\Entity;
use SybaseORM\Attribute\Id;
use SybaseORM\Attribute\Column;
use SybaseORM\Attribute\GeneratedValue;

#[Entity(table: 'usuarios')]
class Usuario
{
    #[Id]
    #[GeneratedValue]
    #[Column(type: 'integer')]
    public ?int $id = null;

    #[Column(type: 'string', length: 100)]
    public string $nombre = '';

    #[Column(type: 'string', length: 255, nullable: true)]
    public ?string $email = null;

    #[Column(type: 'datetime')]
    public ?\DateTimeInterface $creadoEn = null;
}
```

## Atributos PHP principales

| Atributo | Destino | Descripción |
|----------|---------|-------------|
| `#[Entity]` | Clase | Marca una clase como entidad mapeada. Parámetros: `table`, `schema`, `repositoryClass`, `connection` |
| `#[Id]` | Propiedad | Marca la propiedad como clave primaria |
| `#[Column]` | Propiedad | Mapea una propiedad a una columna. Parámetros: `name`, `type`, `nullable`, `length`, `precision`, `scale` |
| `#[GeneratedValue]` | Propiedad | Indica que el valor es generado por la base de datos. Parámetro: `strategy` |
| `#[ManyToOne]` | Propiedad | Relación muchos-a-uno. Parámetros: `targetEntity`, `inversedBy`, `cascade`, `fetch` |
| `#[OneToMany]` | Propiedad | Relación uno-a-muchos. Parámetros: `targetEntity`, `mappedBy`, `cascade`, `fetch`, `orphanRemoval` |
| `#[SoftDelete]` | Clase | Activa eliminación lógica. Parámetro: `column` (por defecto `deleted_at`) |
| `#[HasLifecycleHooks]` | Clase | Activa hooks de ciclo de vida en la entidad |

Para la lista completa de atributos (OneToOne, ManyToMany, Embedded, herencia, hooks), consulte el [manual de mapeo de entidades](docs/usuario-manual/mapeo-entidades.md).

## Relaciones

El ORM soporta relaciones `#[ManyToOne]`, `#[OneToMany]`, `#[OneToOne]` y `#[ManyToMany]` con lazy loading automático mediante proxies y eager loading vía `QueryBuilder::with()`.

Para documentación detallada de relaciones, consulte el [manual de relaciones](docs/usuario-manual/relaciones.md).

## Conexiones múltiples

Use `EntityManagerRegistry` para gestionar conexiones a múltiples bases de datos:

```php
use SybaseORM\ORM\OrmFactory;
use SybaseORM\ORM\EntityManagerRegistry;

$emDefault = OrmFactory::create(['connection' => $configDefault, 'entity_directories' => $dirs]);
$emReportes = OrmFactory::create(['connection' => $configReportes, 'entity_directories' => $dirs]);

$registry = new EntityManagerRegistry([
    'default'  => $emDefault,
    'reportes' => $emReportes,
], defaultConnection: 'default');

// Obtener un manager específico
$em = $registry->getManager('reportes');

// Obtener el manager por defecto
$em = $registry->getDefaultManager();

// Obtener el manager que gestiona una entidad (por su atributo connection)
$em = $registry->getManagerForEntity(Reporte::class);
```

## Opciones de configuración

| Opción | Tipo | Valor por defecto | Descripción |
|--------|------|-------------------|-------------|
| `host` | `string` | `'localhost'` | Host del servidor Sybase ASE |
| `port` | `int` | `5000` | Puerto de conexión |
| `dbname` | `string` | *(requerido)* | Nombre de la base de datos |
| `username` | `string` | `''` | Usuario de conexión |
| `password` | `string` | `''` | Contraseña de conexión |
| `charset` | `string` | `'UTF-8'` | Charset de la conexión |
| `persistent` | `bool` | `false` | Usar conexiones persistentes |
| `charset_conversion` | `bool` | `false` | Activar conversión automática UTF-8 ↔ ISO-8859-1 |
| `read_only` | `bool` | `false` | Modo solo lectura (previene escrituras) |
| `entity_directories` | `string[]` | `[]` | Directorios donde buscar entidades |
| `entity_classes` | `string[]` | `[]` | Clases de entidad explícitas |
| `proxy_directory` | `string` | `sys_get_temp_dir() . '/sybase-orm-proxies'` | Directorio para proxies generados |
| `metadata_cache_dir` | `string\|null` | `null` | Directorio de caché de metadatos |
| `valkey` | `array\|null` | `null` | Configuración de Valkey para caché L2 vía Predis (ver abajo) |
| `second_level_cache` | `SecondLevelCacheInterface\|null` | `null` | Instancia de caché L2 ya configurada |
| `file_permissions` | `int` | `0o666` | Permisos de archivos generados (proxies, cache) |
| `directory_permissions` | `int` | `0o777` | Permisos de directorios generados |

### Caché de segundo nivel (Valkey)

Para activar el caché compartido entre requests:

```php
$em = OrmFactory::create([
    'connection' => $connectionConfig,
    'entity_directories' => [__DIR__ . '/src/Entity'],
    'valkey' => [
        'host' => '127.0.0.1',
        'port' => 6379,
        'password' => null,      // opcional
        'database' => 0,         // opcional
        'timeout' => 2.0,        // segundos
        'prefix' => 'myapp:',    // prefijo de keys
    ],
]);
```

O si ya tenés una instancia de cliente Predis configurada para Valkey:

```php
use Predis\Client;
use SybaseORM\Cache\ValkeyCacheAdapter;

$valkey = new Client([
    'host' => '127.0.0.1',
    'port' => 6379,
]);

$em = OrmFactory::create([
    'connection' => $connectionConfig,
    'entity_directories' => [__DIR__ . '/src/Entity'],
    'second_level_cache' => new ValkeyCacheAdapter($valkey),
]);
```

## Documentación completa

- [Documentación completa](docs/README.md) — Punto de entrada central a toda la documentación
- [Manual de usuario](docs/usuario-manual/README.md) — Guía detallada de cada módulo del ORM
- [Manual de operación](docs/manual-operacion/README.md) — Despliegue, optimización y troubleshooting
- [Manual técnico](docs/manual-tecnico/README.md) — Arquitectura interna, patrones y extensibilidad

## Contribuir

Las contribuciones son bienvenidas. Antes de enviar un PR, consulta la [guía de contribución](docs/manual-tecnico/guias-contribucion.md) para conocer el flujo de trabajo, estándares de código y convenciones del proyecto.

```bash
# Ejecutar tests
composer test

# Análisis estático
composer phpstan

# Formateo de código
composer cs-fix
```

## CLI

```bash
php bin/sybase-orm help               # Show all commands

# Migrations
php bin/sybase-orm migrate            # Run pending migrations
php bin/sybase-orm migrate:rollback   # Rollback last migration
php bin/sybase-orm migrate:status     # Show migration status
php bin/sybase-orm migrate:generate   # Generate migration from entity diff
php bin/sybase-orm migrate:preview    # Preview SQL without executing
php bin/sybase-orm migrate:fresh      # Drop all + re-run (requires --force)
php bin/sybase-orm migrate:reset      # Rollback ALL migrations (requires --force)

# Generators
php bin/sybase-orm make:migration     # Auto-diff entities vs DB, generate migration
php bin/sybase-orm make:migration --empty  # Create empty migration for manual SQL
php bin/sybase-orm make:entity User   # Generate entity class skeleton

# Schema & Cache
php bin/sybase-orm schema:validate    # Validate mapping vs DB schema
php bin/sybase-orm cache:clear        # Clear proxy and metadata caches
php bin/sybase-orm orm:info           # Show all mapped entities

# Advanced Features
php bin/sybase-orm orm:scaffold       # Reverse engineer DB schema to Entity classes
php bin/sybase-orm orm:db:seed        # Run data fixtures to populate database
```

## Criteria API

La Criteria API te permite construir consultas dinámicas de forma orientada a objetos sin concatenar strings. Se integra directamente con el patrón Repositorio:

```php
use SybaseORM\Query\Criteria\Criteria;

$criteria = Criteria::create()
    ->where(Criteria::expr()->eq('status', 'active'))
    ->andWhere(Criteria::expr()->in('role', ['admin', 'manager']))
    ->orderBy(['createdAt' => Criteria::DESC])
    ->setFirstResult(0)
    ->setMaxResults(10);

// Ejecuta la consulta usando el QueryBuilder subyacente
$users = $entityManager->getRepository(User::class)->matching($criteria);
```

## Fixtures / Seeders

Pobla rápidamente tu base de datos para entornos de prueba usando el sistema de Fixtures.

```php
namespace App\Fixture;

use SybaseORM\Fixture\FixtureInterface;
use SybaseORM\ORM\EntityManagerInterface;
use App\Entity\User;

class UserFixture implements FixtureInterface {
    public function load(EntityManagerInterface $em): void {
        $user = new User();
        $user->email = 'admin@app.com';
        $user->status = 'active';
        
        $em->persist($user);
        // NOTA: No es necesario hacer $em->flush(), el FixtureLoader lo hace automáticamente al final.
    }
}
```

Ejecución desde consola:
```bash
# Ejecutar todos los fixtures en database/seeds/
php bin/sybase-orm orm:db:seed --dir=database/seeds

# O especificar una clase directamente
php bin/sybase-orm orm:db:seed --class="App\Fixture\UserFixture"
```

## Eventos de ciclo de vida y auditoría

`HookDispatcher` despacha eventos para entidades administradas por `UnitOfWork`:

- **Eventos por entidad:** `PrePersist`, `PostPersist`, `PreUpdate`, `PostUpdate`, `PreRemove`, `PostRemove` y `PostRestore`.
- **Contexto completo (`ContextAwareEventSubscriberInterface`):** los suscriptores reciben `LifecycleEventContext` con `$changeset` (preservado antes de reemplazar el snapshot en `PostUpdate`), `$entityId` y `$connectionName`.
- **Eventos de lote (`FlushEventSubscriberInterface`):** `FlushEvent::POST_FLUSH` (tras el `COMMIT` del `UnitOfWork`, con `$ownTransaction` indicando si la transacción fue propia) y `FlushEvent::ON_ROLLBACK` (tras rollback, con `$exception`).
- **Política de fallos:** `HookDispatcher::addSubscriber($subscriber, HookDispatcher::FAILURE_POLICY_ISOLATE)` (o `addFlushSubscriber` / `addStatementSubscriber`) captura excepciones del suscriptor, las registra en el logger PSR-3 y continúa sin abortar el `flush()`. El valor por defecto es `FAILURE_POLICY_PROPAGATE`.
- **Escrituras SQL directas (`StatementSubscriberInterface`):** las operaciones que no pasan por `UnitOfWork` (`EntityManager::executeUpdate()`, `QueryBuilder` en modo `execute`, `NativeQuery::executeStatement()` y `ConnectionManager::executeStatement()`) **no** emiten eventos de entidad, pero emiten `StatementExecutedEvent` (`sql`, `params`, `rowCount`, `connectionName`, `timestamp`) cuando `ConnectionManager` tiene un `HookDispatcher` asociado.

`SymfonyEventDispatcherSubscriber` puentea `EntityChangedEvent`, `FlushEvent` y `StatementExecutedEvent` hacia un `Psr\EventDispatcher\EventDispatcherInterface` (requiere `psr/event-dispatcher`).

## Licencia

Este proyecto está licenciado bajo la [Licencia MIT](LICENSE).
