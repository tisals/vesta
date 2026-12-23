<?php
/**
 * Alcance â€” el aislamiento por cliente.
 *
 * Lo que se verifica acÃ¡ es lo que decide si un usuario ve la operaciÃ³n de un
 * cliente u otra:
 *  - El NIT se normaliza (el CRM lo guarda a veces con dÃ­gito de verificaciÃ³n
 *    y a veces sin Ã©l) y la comparaciÃ³n es determinista.
 *  - La allowlist sale del NIT del CRM cruzado con el registro de clientes
 *    (pestaÃ±a `Empresas`), no de una lista escrita a mano.
 *  - Lo que no se puede emparejar se REPORTA: no se descarta en silencio.
 *  - Fail closed: una evaluaciÃ³n sin cliente, o sin permiso, no se devuelve.
 *
 *   php tests/php/alcance.test.php
 */

declare(strict_types=1);

require_once __DIR__ . '/harness.php';

use App\Alcance;
use App\AlcanceCliente;
use App\SsoAuth;

const ENC_EMPRESAS = [
    'identificacion', 'tipo_identificacion', 'Company_name', 'company_Type', 'address',
    'Commercial_Name', 'Ciudad', 'count_employees', 'Estado', 'Email',
];

const ENC_EVALUACIONES_ALC = ['id', 'Medicion', 'id_company', 'anno', 'descripcion', 'Estado', 'Meta'];

/** Las 9 filas reales de la pestaÃ±a Empresas (leÃ­das de la hoja). */
const EMPRESAS_REALES = [
    ['860002964', '14', 'Banco de Bogota S.A.', '18', 'Calle 36 #7-47', '', '11001', '1', '1', 'a@b.com'],
    ['901307114', '14', 'VORTICE S.A.S.', '18', 'CL 98 A 51 72', 'VORTICE STORE', '11001', '', '1', 'v@b.com'],
    ['830057687', '14', 'ATECNO S.A.S', '18', 'Cl. 70a #9-39', '', '11001', '', '1', ''],
    ['9019405708', '14', 'Aval Valor Compartido SAS', '18', 'Ac 100 #13-21', 'AVC', '11001', '', '1', ''],
    ['900903463', '14', 'SOLUCIONES CREATIVAS Y TUR', '18', 'Avenida Duarte', '', '88001', '', '1', ''],
    ['901436224', '14', 'SUPPLYING TOTAL TALENT', '18', '', 'Grupo STT', '11001', '', '1', ''],
    ['800223957', '14', 'CISP SVILUPPO DEL POPOLI', '18', '', 'CISP', '5001', '', '1', ''],
    ['860035827', '14', 'Banco AvVillas', '18', '', 'Av Villas', '11001', '', '1', ''],
    ['900034786', '14', 'Federacion de PequeÃ±os pal', '18', '', 'Fundepalma', '68081', '', '1', ''],
];

function conexionAlcance(array $empresas = null, array $evaluaciones = null): ConexionEnMemoria
{
    return new ConexionEnMemoria([
        'Empresas' => [
            'encabezado' => ENC_EMPRESAS,
            'filas' => $empresas ?? EMPRESAS_REALES,
        ],
        'Evaluaciones' => [
            'encabezado' => ENC_EVALUACIONES_ALC,
            'filas' => $evaluaciones ?? [
                ['8f90ad9f', 'BRP', '860035827', '2026', 'BRP, Afront-AVvillas -2026', '7', '0.8'],
                ['12c335f', 'BRP', '830057687', '2025', 'BRP-ATECNO-2025', '7', ''],
            ],
        ],
    ]);
}

// La sesion se abre ANTES de que el harness imprima: SsoAuth::guardarIdentidad
// la necesita y, si arranca despues, PHP avisa "headers already sent".
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

Prueba::grupo('el NIT se normaliza');

Prueba::igual('830057687', Alcance::nitNormalizado('830057687'), 'NIT de 9 dÃ­gitos queda igual');
Prueba::igual('901940570', Alcance::nitNormalizado('9019405708'), 'con 10 dÃ­gitos, el Ãºltimo es de verificaciÃ³n');
Prueba::igual('830057687', Alcance::nitNormalizado(' 830057687 '), 'los espacios no estorban');
Prueba::igual('', Alcance::nitNormalizado(''), 'vacÃ­o queda vacÃ­o');
Prueba::igual('', Alcance::nitNormalizado(null), 'null queda vacÃ­o');
Prueba::igual('', Alcance::nitNormalizado('sin-nit'), 'texto que no es nÃºmero no se inventa');

Prueba::grupo('el registro de clientes sale de la hoja');

$registro = Alcance::registro(conexionAlcance());
Prueba::igual(9, count($registro), 'nueve clientes');
Prueba::igual('Banco AvVillas', $registro['860035827']['nombre'] ?? null, 'el NIT de AvVillas con su nombre');
Prueba::igual('9019405708', $registro['901940570']['nit'] ?? null, 'el NIT con dÃ­gito se guarda tal cual, la clave es la normalizada');
Prueba::igual('Av Villas', $registro['860035827']['comercial'] ?? null, 'y el nombre comercial');

Prueba::grupo('la allowlist cruza el NIT del CRM con el registro');

$resuelto = Alcance::resolver(conexionAlcance(), ['830057687', '860035827']);
Prueba::igual(
    ['830057687', '860035827'],
    $resuelto['permitidos'],
    'los dos clientes del usuario quedan permitidos con el NIT de la hoja'
);

$conVariante = Alcance::resolver(conexionAlcance(), ['901940570']);
Prueba::igual(
    ['9019405708'],
    $conVariante['permitidos'],
    'si el CRM trae el NIT sin dÃ­gito de verificaciÃ³n, el permitido es el de la hoja'
);

Prueba::grupo('lo que no empareja se reporta, no se pierde');

$conDesconocido = Alcance::resolver(conexionAlcance(), ['830057687', '111111111']);
Prueba::igual(['111111111'], $conDesconocido['sin_cliente'], 'una entidad del usuario que no es cliente del BRP se reporta');
Prueba::igual(
    8,
    count($conDesconocido['sin_crm']),
    'y los clientes del BRP que el CRM no conoce tambiÃ©n (8 de 9)'
);
Prueba::afirmar(
    in_array('860035827', $conDesconocido['sin_crm'], true),
    'el reporte nombra al cliente que falta, no solo lo cuenta'
);

Prueba::grupo('fail closed');

Prueba::afirmar(
    Alcance::puedeVer(conexionAlcance(), '8f90ad9f', ['860035827']),
    'con el cliente permitido, la evaluaciÃ³n se ve'
);
Prueba::afirmar(
    !Alcance::puedeVer(conexionAlcance(), '12c335f', ['860035827']),
    'una evaluaciÃ³n de otro cliente no se ve'
);
Prueba::afirmar(
    !Alcance::puedeVer(conexionAlcance(), '8f90ad9f', []),
    'sin allowlist no se ve nada'
);
Prueba::afirmar(
    !Alcance::puedeVer(conexionAlcance(), 'no-existe', ['860035827']),
    'una evaluaciÃ³n inexistente no se ve'
);

Prueba::igual('860035827', Alcance::nitDeEvaluacion(conexionAlcance(), '8f90ad9f'), 'el NIT de la evaluaciÃ³n');
Prueba::nulo(Alcance::nitDeEvaluacion(conexionAlcance(), 'no-existe'), 'si no existe, no hay NIT');

Prueba::grupo('el cliente del gateway: permisos por app');

$gateway = new AlcanceCliente('https://mercury.test', 'vesta', static function (string $metodo, string $url, array $cabeceras, ?string $cuerpo): ?array {
    return ['estado' => 200, 'cuerpo' => (string)json_encode([
        'success' => true,
        'data' => [
            'app' => ['id' => 8, 'slug' => 'vesta'],
            'permisos' => [
                ['entidad_id' => 2438, 'entidad_nombre' => 'Deseguridad.net', 'identificacion' => '860035827', 'estado' => 'Activo'],
                ['entidad_id' => 2593, 'entidad_nombre' => 'Tecnoinnsoft SAS BIC', 'identificacion' => '830057687', 'estado' => 'Activo'],
            ],
            'total_entidades' => 2,
        ],
    ])];
});

$permisos = $gateway->permisosDeApp('token-sanctum');
Prueba::afirmar($permisos['ok'], 'la llamada al gateway responde');
Prueba::igual(['860035827', '830057687'], $permisos['nits'], 'y trae los NITs de las entidades con la app activa');
Prueba::igual(2, $permisos['recibidos'], 'y cuenta las filas que le llegan');
Prueba::igual([], $permisos['sin_identificacion'], 'cuando todas traen NIT, no hay ninguna sin identificar');

Prueba::grupo('una entidad que llega SIN NIT se reporta, no se pierde en silencio');

$gatewaySinNit = new AlcanceCliente('https://mercury.test', 'vesta', static function (): ?array {
    return ['estado' => 200, 'cuerpo' => (string)json_encode([
        'success' => true,
        'data' => [
            'app' => ['id' => 8, 'slug' => 'vesta'],
            'permisos' => [
                ['entidad_id' => 2197, 'entidad_nombre' => 'Aval Valor Compartido SAS', 'identificacion' => '', 'estado' => 'Activo'],
                ['entidad_id' => 2593, 'entidad_nombre' => 'Tecnoinnsoft SAS BIC', 'identificacion' => '830057687', 'estado' => 'Activo'],
            ],
            'total_entidades' => 2,
        ],
    ])];
});
$sinNit = $gatewaySinNit->permisosDeApp('token-sanctum');
Prueba::igual(2, $sinNit['recibidos'], 'el gateway cuenta las filas que le llegan');
Prueba::igual(['830057687'], $sinNit['nits'], 'y saca el NIT de las que lo traen');
Prueba::igual(
    [['entidad_id' => '2197', 'entidad_nombre' => 'Aval Valor Compartido SAS']],
    $sinNit['sin_identificacion'],
    'la que llega sin NIT se reporta con su entidad, no se descarta en silencio'
);

Prueba::grupo('la entidad sin NIT se empareja por nombre (y el emparejamiento queda a la vista)');

$porNombre = Alcance::resolver(conexionAlcance(), ['830057687'], $sinNit['sin_identificacion']);
Prueba::igual(
    ['830057687', '9019405708'],
    $porNombre['permitidos'],
    'la entidad sin NIT se empareja con el cliente de la hoja por su nombre'
);
Prueba::igual(
    ['Aval Valor Compartido SAS'],
    $porNombre['por_nombre'],
    'y el emparejamiento por nombre queda reportado'
);
Prueba::igual([], $porNombre['sin_identificacion'], 'no queda ninguna entidad sin resolver');

$desconocida = Alcance::resolver(
    conexionAlcance(),
    [],
    [['entidad_id' => '777', 'entidad_nombre' => 'Cliente Que No Existe']]
);
Prueba::igual([], $desconocida['permitidos'], 'un nombre que no esta en la hoja NO da acceso (fail closed)');
Prueba::igual(
    ['777'],
    $desconocida['sin_identificacion'],
    'y la entidad queda reportada como sin resolver'
);

Prueba::grupo('el nombre se compara sin el sufijo societario (el CRM no lo manda)');

/*
 * El CRM llama a la entidad "AVAL VALOR COMPARTIDO" y la hoja la tiene como
 * "Aval Valor Compartido SAS": el sufijo societario no es parte del nombre.
 */
$conSufijo = Alcance::resolver(
    conexionAlcance(),
    [],
    [['entidad_id' => '2197', 'entidad_nombre' => 'AVAL VALOR COMPARTIDO']]
);
Prueba::igual(
    ['9019405708'],
    $conSufijo['permitidos'],
    'el nombre del CRM empareja con el cliente de la hoja aunque le falte el sufijo'
);
Prueba::igual(
    ['AVAL VALOR COMPARTIDO'],
    $conSufijo['por_nombre'],
    'y el emparejamiento queda reportado'
);

$ambiguo = Alcance::resolver(
    conexionAlcance(
        [
            ['9019405708', '14', 'Aval Valor Compartido SAS', '18', '', 'AVC', '11001', '', '1', ''],
            ['830057687', '14', 'Aval Valor Compartido LTDA', '18', '', 'AVC', '11001', '', '1', ''],
        ]
    ),
    [],
    [['entidad_id' => '2197', 'entidad_nombre' => 'AVAL VALOR COMPARTIDO']]
);
Prueba::igual([], $ambiguo['permitidos'], 'si dos clientes comparten el nombre sin sufijo, NO hay acceso (fail closed)');
Prueba::igual(['2197'], $ambiguo['sin_identificacion'], 'y la entidad queda reportada');

Prueba::grupo('un NIT que no es numero se reporta, no se tira');

$raro = Alcance::resolver(conexionAlcance(), ['sin-nit']);
Prueba::igual(['sin-nit'], $raro['sin_cliente'], 'el NIT sin digitos se reporta como cliente desconocido');
Prueba::igual([], $raro['permitidos'], 'y no da acceso a nada');

$gatewayVacio = new AlcanceCliente('https://mercury.test', 'vesta', static fn(): ?array => ['estado' => 404, 'cuerpo' => '{"success":false,"error":"sin acceso"}']);
$sinAcceso = $gatewayVacio->permisosDeApp('token-sanctum');
Prueba::afirmar(!$sinAcceso['ok'], 'sin acceso a la app, no hay permisos');
Prueba::igual([], $sinAcceso['nits'], 'y la allowlist queda vacÃ­a (fail closed)');

Prueba::grupo('la sesion guarda los permitidos como nits (allowlist del usuario)');
putenv('SSO_REQUIRED=1');
$resuelto = Alcance::resolver(conexionAlcance(), ['860035827', '830057687']);
Prueba::igual(['860035827', '830057687'], $resuelto['permitidos'], 'el resolver deja la allowlist en permitidos');
SsoAuth::guardarIdentidad(['id' => 1], ['2438'], [], $resuelto);
Prueba::igual(['860035827', '830057687'], SsoAuth::permitidos(), 'la sesion la expone como nits (lo que lee la PWA)');
Prueba::igual(['860035827', '830057687'], SsoAuth::alcance()['nits'], 'y el alcance de la sesion no queda vacio');

Prueba::cerrar();
