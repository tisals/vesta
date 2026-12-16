<?php
/**
 * Alcance — el aislamiento por cliente.
 *
 * Lo que se verifica acá es lo que decide si un usuario ve la operación de un
 * cliente u otra:
 *  - El NIT se normaliza (el CRM lo guarda a veces con dígito de verificación
 *    y a veces sin él) y la comparación es determinista.
 *  - La allowlist sale del NIT del CRM cruzado con el registro de clientes
 *    (pestaña `Empresas`), no de una lista escrita a mano.
 *  - Lo que no se puede emparejar se REPORTA: no se descarta en silencio.
 *  - Fail closed: una evaluación sin cliente, o sin permiso, no se devuelve.
 *
 *   php tests/php/alcance.test.php
 */

declare(strict_types=1);

require_once __DIR__ . '/harness.php';

use App\Alcance;
use App\CrmCliente;

const ENC_EMPRESAS = [
    'identificacion', 'tipo_identificacion', 'Company_name', 'company_Type', 'address',
    'Commercial_Name', 'Ciudad', 'count_employees', 'Estado', 'Email',
];

const ENC_EVALUACIONES_ALC = ['id', 'Medicion', 'id_company', 'anno', 'descripcion', 'Estado', 'Meta'];

/** Las 9 filas reales de la pestaña Empresas (leídas de la hoja). */
const EMPRESAS_REALES = [
    ['860002964', '14', 'Banco de Bogota S.A.', '18', 'Calle 36 #7-47', '', '11001', '1', '1', 'a@b.com'],
    ['901307114', '14', 'VORTICE S.A.S.', '18', 'CL 98 A 51 72', 'VORTICE STORE', '11001', '', '1', 'v@b.com'],
    ['830057687', '14', 'ATECNO S.A.S', '18', 'Cl. 70a #9-39', '', '11001', '', '1', ''],
    ['9019405708', '14', 'Aval Valor Compartido SAS', '18', 'Ac 100 #13-21', 'AVC', '11001', '', '1', ''],
    ['900903463', '14', 'SOLUCIONES CREATIVAS Y TUR', '18', 'Avenida Duarte', '', '88001', '', '1', ''],
    ['901436224', '14', 'SUPPLYING TOTAL TALENT', '18', '', 'Grupo STT', '11001', '', '1', ''],
    ['800223957', '14', 'CISP SVILUPPO DEL POPOLI', '18', '', 'CISP', '5001', '', '1', ''],
    ['860035827', '14', 'Banco AvVillas', '18', '', 'Av Villas', '11001', '', '1', ''],
    ['900034786', '14', 'Federacion de Pequeños pal', '18', '', 'Fundepalma', '68081', '', '1', ''],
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

Prueba::grupo('el NIT se normaliza');

Prueba::igual('830057687', Alcance::nitNormalizado('830057687'), 'NIT de 9 dígitos queda igual');
Prueba::igual('901940570', Alcance::nitNormalizado('9019405708'), 'con 10 dígitos, el último es de verificación');
Prueba::igual('830057687', Alcance::nitNormalizado(' 830057687 '), 'los espacios no estorban');
Prueba::igual('', Alcance::nitNormalizado(''), 'vacío queda vacío');
Prueba::igual('', Alcance::nitNormalizado(null), 'null queda vacío');
Prueba::igual('', Alcance::nitNormalizado('sin-nit'), 'texto que no es número no se inventa');

Prueba::grupo('el registro de clientes sale de la hoja');

$registro = Alcance::registro(conexionAlcance());
Prueba::igual(9, count($registro), 'nueve clientes');
Prueba::igual('Banco AvVillas', $registro['860035827']['nombre'] ?? null, 'el NIT de AvVillas con su nombre');
Prueba::igual('9019405708', $registro['901940570']['nit'] ?? null, 'el NIT con dígito se guarda tal cual, la clave es la normalizada');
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
    'si el CRM trae el NIT sin dígito de verificación, el permitido es el de la hoja'
);

Prueba::grupo('lo que no empareja se reporta, no se pierde');

$conDesconocido = Alcance::resolver(conexionAlcance(), ['830057687', '111111111']);
Prueba::igual(['111111111'], $conDesconocido['sin_cliente'], 'una entidad del usuario que no es cliente del BRP se reporta');
Prueba::igual(
    8,
    count($conDesconocido['sin_crm']),
    'y los clientes del BRP que el CRM no conoce también (8 de 9)'
);
Prueba::afirmar(
    in_array('860035827', $conDesconocido['sin_crm'], true),
    'el reporte nombra al cliente que falta, no solo lo cuenta'
);

Prueba::grupo('fail closed');

Prueba::afirmar(
    Alcance::puedeVer(conexionAlcance(), '8f90ad9f', ['860035827']),
    'con el cliente permitido, la evaluación se ve'
);
Prueba::afirmar(
    !Alcance::puedeVer(conexionAlcance(), '12c335f', ['860035827']),
    'una evaluación de otro cliente no se ve'
);
Prueba::afirmar(
    !Alcance::puedeVer(conexionAlcance(), '8f90ad9f', []),
    'sin allowlist no se ve nada'
);
Prueba::afirmar(
    !Alcance::puedeVer(conexionAlcance(), 'no-existe', ['860035827']),
    'una evaluación inexistente no se ve'
);

Prueba::igual('860035827', Alcance::nitDeEvaluacion(conexionAlcance(), '8f90ad9f'), 'el NIT de la evaluación');
Prueba::nulo(Alcance::nitDeEvaluacion(conexionAlcance(), 'no-existe'), 'si no existe, no hay NIT');

Prueba::grupo('el cliente del CRM: permisos por app');

$crm = new CrmCliente('https://crm.test/api/v1', 'asistencia', static function (string $metodo, string $url, array $cabeceras, ?string $cuerpo): ?array {
    return ['estado' => 200, 'cuerpo' => (string)json_encode([
        'success' => true,
        'data' => [
            ['entidad_id' => 2438, 'entidad_nombre' => 'Banco AvVillas', 'identificacion' => '860035827', 'estado' => 'Activo'],
            ['entidad_id' => 2593, 'entidad_nombre' => 'ATECNO S.A.S', 'identificacion' => '830057687', 'estado' => 'Activo'],
        ],
    ])];
});

$permisos = $crm->permisosDeApp('token-sanctum');
Prueba::afirmar($permisos['ok'], 'la llamada al CRM responde');
Prueba::igual(['860035827', '830057687'], $permisos['nits'], 'y trae los NITs de las entidades con la app activa');

$crmVacio = new CrmCliente('https://crm.test/api/v1', 'asistencia', static fn(): ?array => ['estado' => 404, 'cuerpo' => '{"success":false,"error":"sin acceso"}']);
$sinAcceso = $crmVacio->permisosDeApp('token-sanctum');
Prueba::afirmar(!$sinAcceso['ok'], 'sin acceso a la app, no hay permisos');
Prueba::igual([], $sinAcceso['nits'], 'y la allowlist queda vacía (fail closed)');

Prueba::cerrar();
