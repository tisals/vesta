<?php
/**
 * Identidad resuelta → roles y acceso a las programaciones de Asistencia.
 *
 * Cubre el P1 de L35: las rutas leían `$identidad['email']` y
 * `$identidad['rol']` en el nivel de arriba cuando la identidad es anidada
 * (`usuario.{email, rol_id, rol_nombre}`). Acá se prueba la resolución de
 * roles y que el servicio de Asistencia falle cerrado.
 *
 * Run: php tests/php/asistencia.test.php
 */

declare(strict_types=1);

require_once __DIR__ . '/harness.php';

use App\AccesoDenegado;
use App\AsistenciaService;
use App\Roles;

const ENC_PROGRAMACIONES = ['id', 'id_evaluacion', 'id_lugar', 'fecha', 'hora_inicio', 'psicologo', 'Estado'];
const ENC_PROVEEDORES = ['Telefono', 'Nombre', 'Email'];
const ENC_LUGARES = ['id', 'area_oficina', 'address'];
const ENC_PARAMETROS = ['id', 'nombre', 'campo', 'habilitado', 'created_at', 'updated_at'];
const ENC_EVALUACIONES = ['id', 'Medicion', 'id_company', 'anno', 'descripcion', 'Estado', 'created_at', 'updated_at', 'Psicologo Lider'];
const ENC_EMPRESAS = ['identificacion', 'Company_name', 'Commercial_Name'];
const ENC_EMPLEADOS = ['id', 'Cedula', 'Nombre_completo', 'Desc_Cargo', 'Forma', 'evaluacion_id', 'Estado'];
const ENC_ASISTENCIAS = [
    'id', 'Id_empleado', 'datetime', 'forma_aplicada', 'Observaciones', 'Id_programacion',
    'tipo_asistencia', 'estado', 'Lista_asistencia', 'Diligencia', 'motivo', 'firma', 'created_at',
];
const ENC_RESULTADOS = ['cedula', 'fecha', 'encuesta', 'observacion de aplicacion', 'notas', 'cruce con retirados'];

function fixtureAsistencia(): ConexionEnMemoria
{
    return new ConexionEnMemoria([
        'Programaciones' => ['encabezado' => ENC_PROGRAMACIONES, 'filas' => [
            ['prog-ana', 'EV1', 'L1', '10/01/2026', '08:00', '3001', '7'],
            ['prog-luis', 'EV1', 'L1', '11/01/2026', '08:00', '3002', '6'],
            ['prog-otro', 'EV2', 'L1', '12/01/2026', '08:00', '3002', '6'],
        ]],
        'Proveedores' => ['encabezado' => ENC_PROVEEDORES, 'filas' => [
            ['3001', 'Ana Psicóloga', 'Ana@Ejemplo.com'],
            ['3002', 'Luis Psicólogo', 'luis@ejemplo.com'],
        ]],
        'Lugares' => ['encabezado' => ENC_LUGARES, 'filas' => [
            ['L1', 'Sede 1', 'Calle 1'],
        ]],
        'Parametros' => ['encabezado' => ENC_PARAMETROS, 'filas' => [
            ['6', 'Pendiente', 'Estado_transaccional', 'Y', '', ''],
            ['7', 'En proceso', 'Estado_transaccional', 'Y', '', ''],
            ['9', 'Finalizado', 'Estado_transaccional', 'Y', '', ''],
        ]],
        'Evaluaciones' => ['encabezado' => ENC_EVALUACIONES, 'filas' => [
            ['EV1', 'BRP', '900', '2026', 'BRP EV1', '7', '', '', ''],
            ['EV2', 'BRP', '901', '2026', 'BRP EV2', '7', '', '', ''],
        ]],
        'Empresas' => ['encabezado' => ENC_EMPRESAS, 'filas' => [
            ['900', 'Empresa 900', 'Empresa 900'],
            ['901', 'Empresa 901', 'Empresa 901'],
        ]],
        'Empleados' => ['encabezado' => ENC_EMPLEADOS, 'filas' => [
            ['EV1-1', '1001', 'PERSONA UNO', 'CARGO', 'A', 'EV1', '1'],
            ['EV2-1', '2001', 'PERSONA DOS', 'CARGO', 'B', 'EV2', '1'],
        ]],
        'Asistencias' => ['encabezado' => ENC_ASISTENCIAS, 'filas' => [
            ['a1', 'EV1-1', '10/01/2026 08:30', 'A', '', 'prog-ana', '23', '20', '', 'Aplicó', '', '', '10/01/2026 09:00'],
        ]],
        'resultados' => ['encabezado' => ENC_RESULTADOS, 'filas' => []],
    ]);
}

// --------------------------------------------------------------------------
Prueba::grupo('identidad → roles');

$local = Roles::desdeIdentidad(null, false);
Prueba::afirmar($local['esAdmin'], 'sin SSO (local) es admin');
Prueba::afirmar($local['puedeVerAplicacion'], 'sin SSO (local) ve Aplicación');

/*
 * EL ROL SE RESUELVE POR NOMBRE (L38).
 *
 * El CRM manda el nombre del rol y, por app, el rol que el usuario tiene EN
 * ella. El `rol_id` global no dice nada de esta app: el 2 es "Comercial" en
 * la base del CRM y "Psicólogo" en la que se sembró antes.
 */
$ana = Roles::desdeIdentidad([
    'usuario' => ['id' => 2, 'email' => 'Ana@Ejemplo.com', 'name' => 'Ana'],
    'rol' => ['id' => 7, 'nombre' => 'Psicólogo'],
    'tenants' => [],
    'permisos' => [],
], true);
Prueba::igual('ana@ejemplo.com', $ana['email'], 'el email se lee de usuario.email y se normaliza');
Prueba::igual(7, $ana['rolId'], 'el rol se resuelve por nombre (y su id acompaña)');
Prueba::igual('Psicólogo', $ana['rolNombre'], 'el nombre del rol es el que manda');
Prueba::afirmar($ana['esPsicologo'], 'el rol "Psicólogo" es del equipo');
Prueba::afirmar(!$ana['esAdmin'], 'una psicóloga no es admin');
Prueba::afirmar(!$ana['esLider'], 'una psicóloga no es líder');
Prueba::afirmar(
    $ana['puedeVerAplicacion'],
    'la psicóloga ve Aplicación: el rol por nombre sí la identifica'
);
Prueba::igual('Psicólogo', $ana['rolTexto'], 'el rol se traduce a un texto legible');

/* El caso real: rol global "Comercial" (id 2) y rol de la app "Administrador de app". */
$director = Roles::desdeIdentidad([
    'usuario' => ['id' => 1, 'email' => 'direccion.tis@gmail.com'],
    'rol' => ['id' => 2, 'nombre' => 'Comercial'],
    'apps' => [
        ['slug' => 'vesta', 'nombre' => 'Vesta', 'rol' => 'Administrador de app', 'rol_id' => 8],
    ],
    'tenants' => [],
    'permisos' => [],
], true);
Prueba::afirmar($director['esAdmin'], 'el rol EN LA app manda: es admin de Vesta');
Prueba::afirmar($director['esSuperAdmin'], 'y el admin de la app es super admin (ve las acciones de infraestructura)');
Prueba::afirmar(
    $director['puedeVerAplicacion'],
    'el admin de Vesta ve Aplicación aunque su rol global sea Comercial'
);
Prueba::igual('Administrador de app', $director['rolNombre'], 'se muestra el rol de la app');

/* La líder del programa administra el programa, no la cuenta de Google. */
$lider = Roles::desdeIdentidad([
    'usuario' => ['id' => 5, 'email' => 'lider@ejemplo.com'],
    'rol' => ['id' => 2, 'nombre' => 'Comercial'],
    'apps' => [['slug' => 'vesta', 'nombre' => 'Vesta', 'rol' => 'Psicólogo líder', 'rol_id' => 6]],
    'tenants' => [],
    'permisos' => [],
], true);
Prueba::afirmar($lider['esAdmin'], 'la líder del programa ve el grupo de Administración');
Prueba::afirmar(!$lider['esSuperAdmin'], 'pero NO es super admin: lo de Google no le toca');

/* Sin rol en la app: se usa el global. */
$comercial = Roles::desdeIdentidad([
    'usuario' => ['id' => 3, 'email' => 'comercial@ejemplo.com'],
    'rol' => ['id' => 2, 'nombre' => 'Comercial'],
    'apps' => [['slug' => 'otra', 'nombre' => 'Otra', 'rol' => 'Administrador de app', 'rol_id' => 8]],
    'tenants' => [],
    'permisos' => [],
], true);
Prueba::afirmar(!$comercial['esAdmin'], 'el rol de otra app no cuenta');
Prueba::afirmar(
    !$comercial['puedeVerAplicacion'],
    'un Comercial sin rol en Vesta no ve Aplicación (fail-closed)'
);

$admin = Roles::desdeIdentidad([
    'usuario' => ['id' => 4, 'email' => 'persona@ejemplo.com'],
    'rol' => ['id' => 1, 'nombre' => 'SuperAdmin'],
    'tenants' => [],
    'permisos' => [],
], true);
Prueba::afirmar($admin['esAdmin'], 'el rol "SuperAdmin" es admin');
Prueba::afirmar($admin['esLider'], 'admin también es líder');
Prueba::afirmar($admin['puedeVerAplicacion'], 'el admin ve Aplicación');
Prueba::igual('Administrador', $admin['rolTexto'], 'el admin se muestra como Administrador');

$lider = Roles::desdeIdentidad([
    'usuario' => ['id' => 5, 'email' => 'lider@ejemplo.com'],
    'rol' => ['id' => 6, 'nombre' => 'Psicólogo líder'],
    'tenants' => [],
    'permisos' => [],
], true);
Prueba::afirmar($lider['esLider'], 'el rol "Psicólogo líder" es líder');
Prueba::afirmar($lider['puedeVerAplicacion'], 'la líder ve Aplicación');
Prueba::igual('Psicólogo líder', $lider['rolTexto'], 'la líder se muestra como tal');

$cliente = Roles::desdeIdentidad([
    'usuario' => ['id' => 6, 'email' => 'cliente@empresa.com'],
    'rol' => ['id' => 5, 'nombre' => 'Cliente'],
    'tenants' => [],
    'permisos' => [],
], true);
Prueba::afirmar($cliente['esCliente'], 'el rol "Cliente" es cliente');
Prueba::afirmar(!$cliente['puedeVerAplicacion'], 'el cliente no ve el menú de Aplicación');
Prueba::igual('Cliente', $cliente['rolTexto'], 'el cliente se muestra como Cliente');

$nulo = Roles::desdeIdentidad([
    'usuario' => ['id' => 7, 'email' => 'x@ejemplo.com', 'name' => 'X'],
    'tenants' => [],
    'permisos' => [],
], true);
Prueba::afirmar(!$nulo['rolConocido'], 'sin rol ni nombre: rol desconocido');
Prueba::afirmar(!$nulo['esAdmin'] && !$nulo['esCliente'], 'rol desconocido no es admin ni cliente');
Prueba::afirmar(
    !$nulo['puedeVerAplicacion'],
    'rol desconocido NO ve Aplicación: no se sabe si es cliente'
);
Prueba::igual('Sin rol', $nulo['rolTexto'], 'sin rol se muestra "Sin rol" (información, no se inventa)');
Prueba::igual('x@ejemplo.com', $nulo['email'], 'el email sigue saliendo aunque el rol sea null');

/*
 * Sin nombre pero con número: se cae al mapeo del RoleSeeder del CRM.
 * El 2 es "Comercial" (no un rol de campo) y el 7 "Psicólogo".
 */
$porNumero = Roles::desdeIdentidad([
    'usuario' => ['id' => 8, 'email' => 'por-numero@ejemplo.com', 'rol_id' => 7],
    'tenants' => [],
    'permisos' => [],
], true);
Prueba::afirmar($porNumero['esPsicologo'], 'sin nombre, el id 7 del CRM es Psicólogo');
Prueba::afirmar($porNumero['puedeVerAplicacion'], 'y ese psicólogo ve Aplicación');

$porNumeroCliente = Roles::desdeIdentidad([
    'usuario' => ['id' => 9, 'email' => 'cliente2@empresa.com', 'rol_id' => 5],
    'tenants' => [],
    'permisos' => [],
], true);
Prueba::afirmar($porNumeroCliente['esCliente'], 'sin nombre, el id 5 del CRM es Cliente');
Prueba::afirmar(!$porNumeroCliente['puedeVerAplicacion'], 'y ese cliente no ve Aplicación');

/*
 * Cuando el CRM esté listo (roles confiables), la regla es la de siempre:
 * rol conocido y no cliente. Se prueba con el override para no depender de
 * una constante que todavía vale false.
 */
$psicologaConfiable = Roles::desdeIdentidad([
    'usuario' => ['id' => 2, 'email' => 'ana@ejemplo.com', 'rol_id' => 7],
    'tenants' => [],
    'permisos' => [],
], true, true);
Prueba::afirmar(
    $psicologaConfiable['puedeVerAplicacion'],
    'con el CRM confiable, la psicóloga ve Aplicación'
);

$clienteConfiable = Roles::desdeIdentidad([
    'usuario' => ['id' => 4, 'email' => 'cliente@empresa.com', 'rol_id' => 5, 'rol_nombre' => 'Cliente'],
    'tenants' => [],
    'permisos' => [],
], true, true);
Prueba::afirmar(
    !$clienteConfiable['puedeVerAplicacion'],
    'con el CRM confiable, el cliente sigue sin ver Aplicación'
);

$nuloConfiable = Roles::desdeIdentidad([
    'usuario' => ['id' => 5, 'email' => 'x@ejemplo.com', 'rol_id' => null],
    'tenants' => [],
    'permisos' => [],
], true, true);
Prueba::afirmar(
    !$nuloConfiable['puedeVerAplicacion'],
    'con el CRM confiable, un rol que sigue en null tampoco ve Aplicación'
);

$rolString = Roles::desdeIdentidad([
    'usuario' => ['id' => 6, 'email' => 'otro@ejemplo.com', 'rol' => 'superadmin'],
    'tenants' => [],
    'permisos' => [],
], true);
Prueba::afirmar($rolString['esAdmin'], 'rol como texto "superadmin" es admin');

$correoAdmin = Roles::desdeIdentidad([
    'usuario' => ['id' => 7, 'email' => 'admin@cliente.com', 'rol_id' => null],
    'tenants' => [],
    'permisos' => [],
], true);
Prueba::afirmar($correoAdmin['esAdmin'], 'correo admin@ sigue entrando como admin');

$comodin = Roles::desdeIdentidad([
    'usuario' => ['id' => 8, 'email' => 'perm@ejemplo.com', 'rol_id' => null],
    'tenants' => [],
    'permisos' => ['*'],
], true);
Prueba::afirmar($comodin['esAdmin'], 'permiso comodín * es admin');

// --------------------------------------------------------------------------
Prueba::grupo('listarProgramaciones filtra por dueño y falla cerrado');

$servicio = new AsistenciaService(fixtureAsistencia());

$anaLista = $servicio->listarProgramaciones('ana@ejemplo.com', false);
Prueba::igual(['prog-ana'], array_column($anaLista['programaciones'], 'id'), 'Ana ve solo su programación');
Prueba::igual('prog-ana', $anaLista['sesionActivaId'], 'la sesión activa es la suya');

$mayus = $servicio->listarProgramaciones('ANA@EJEMPLO.COM', false);
Prueba::igual(1, count($mayus['programaciones']), 'el email se compara sin distinguir mayúsculas');

$sinEmail = $servicio->listarProgramaciones(null, false);
Prueba::igual([], $sinEmail['programaciones'], 'no admin sin email no ve nada (fail closed)');
$vacio = $servicio->listarProgramaciones('', false);
Prueba::igual([], $vacio['programaciones'], 'no admin con email vacío no ve nada');

$adminLista = $servicio->listarProgramaciones('ana@ejemplo.com', true);
Prueba::igual(3, count($adminLista['programaciones']), 'admin ve todas las programaciones');

// --------------------------------------------------------------------------
Prueba::grupo('exigirAcceso autoriza solo al dueño o a admin/líder');

$datos = $servicio->exigirAcceso('prog-ana', 'ana@ejemplo.com', false);
Prueba::igual('EV1', $datos['evaluacionId'], 'la dueña accede y obtiene la evaluación');

$denegado = false;
try {
    $servicio->exigirAcceso('prog-ana', 'luis@ejemplo.com', false);
} catch (AccesoDenegado $e) {
    $denegado = $e->getCode() === 403;
}
Prueba::afirmar($denegado, 'otro psicólogo recibe 403 sobre una programación ajena');

$denegadoVacio = false;
try {
    $servicio->exigirAcceso('prog-ana', '', false);
} catch (AccesoDenegado $e) {
    $denegadoVacio = $e->getCode() === 403;
}
Prueba::afirmar($denegadoVacio, 'email vacío nunca coincide con el dueño');

$noExiste = false;
try {
    $servicio->exigirAcceso('prog-x', 'ana@ejemplo.com', false);
} catch (AccesoDenegado $e) {
    $noExiste = $e->getCode() === 404;
}
Prueba::afirmar($noExiste, 'programación inexistente → 404');

$adminDatos = $servicio->exigirAcceso('prog-luis', '', true);
Prueba::igual('prog-luis', $adminDatos['id'], 'admin/líder accede sin ser dueño');

// --------------------------------------------------------------------------
Prueba::grupo('acciones de campo rechazan programación o evaluación ajena');

$negar = static function (callable $accion): bool {
    try {
        $accion();
        return false;
    } catch (AccesoDenegado) {
        return true;
    }
};

Prueba::afirmar(
    $negar(fn () => $servicio->abrirSesion('prog-ana', 'luis@ejemplo.com')),
    'abrir sesión ajena se rechaza'
);
Prueba::afirmar(
    $negar(fn () => $servicio->cerrarSesion('prog-ana', 'luis@ejemplo.com')),
    'cerrar sesión ajena se rechaza'
);
Prueba::afirmar(
    $negar(fn () => $servicio->asignarParticipante('prog-ana', 'EV1-1', 'luis@ejemplo.com')),
    'asignar en sesión ajena se rechaza'
);
Prueba::afirmar(
    $negar(fn () => $servicio->marcarParticipante('prog-ana', 'EV1-1', 'aplico', 'luis@ejemplo.com')),
    'marcar en sesión ajena se rechaza'
);
Prueba::afirmar(
    $negar(fn () => $servicio->asignarParticipante('prog-ana', 'EV2-1', 'ana@ejemplo.com')),
    'asignar un empleado de otra evaluación se rechaza'
);
Prueba::afirmar(
    $negar(fn () => $servicio->crearEmpleadoYAsignar('EV2', 'prog-ana', ['cedula' => '9', 'nombre' => 'X'], 'ana@ejemplo.com')),
    'crear empleado con evaluación que no es la de la programación se rechaza'
);
Prueba::afirmar(
    $negar(fn () => $servicio->buscarEmpleados('EV2', 'prog-ana', '', 'ana@ejemplo.com')),
    'buscar empleados de otra evaluación en la programación se rechaza'
);
Prueba::afirmar(
    !$negar(fn () => $servicio->buscarEmpleados('EV1', 'prog-ana', '', 'ana@ejemplo.com')),
    'buscar empleados de la evaluación correcta sí funciona'
);
$encontrados = $servicio->buscarEmpleados('EV1', 'prog-ana', '', 'ana@ejemplo.com');
Prueba::igual(['EV1-1'], array_column($encontrados, 'id'), 'solo trae empleados de EV1');

$abierta = $servicio->abrirSesion('prog-luis', 'luis@ejemplo.com');
Prueba::igual('prog-luis', $abierta['programacion']['id'], 'el dueño sí puede abrir su programación');

Prueba::cerrar();
