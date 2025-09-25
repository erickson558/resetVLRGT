<?php
// Configuración inicial
ini_set('max_execution_time', 0);
date_default_timezone_set('America/Guatemala');

// Configuración de buffers para salida en tiempo real
header('Content-Type: text/html; charset=UTF-8');
ob_implicit_flush(true);
while (ob_get_level()) ob_end_flush();

// Función para timestamp detallado
function timestamp() {
    $microtime = explode(' ', microtime());
    $milis = str_pad((int)($microtime[0] * 1000), 3, '0', STR_PAD_LEFT);
    return "[" . date('Y-m-d H:i:s') . ".$milis]";
}

// Función para enviar mensajes al frontend
function enviarMensaje($mensaje) {
    $mensaje = str_replace(array("\n", "\r", "'"), array('\\n', '', "\\'"), $mensaje);
    $mensaje = htmlspecialchars($mensaje, ENT_QUOTES, 'UTF-8');
    echo "<script>"
         . "if(parent && parent.actualizarConsola) parent.actualizarConsola('$mensaje');"
         . "</script>\n";
    ob_flush();
    flush();
}

// Función para actualizar progreso
function actualizarProgreso($progreso, $enviados, $total) {
    echo "<script>"
         . "if(parent && parent.actualizarBarraEnvio) parent.actualizarBarraEnvio($progreso);"
         . "if(parent && parent.actualizarContadores) parent.actualizarContadores($enviados, $total);"
         . "</script>\n";
    ob_flush();
    flush();
}

/**
 * Función para generar XML (NUEVA VERSIÓN SOLICITADA)
 * - UTF-8
 * - WS-Security (wsse)
 * - Context cai3g1.2
 * - Set -> MOType PrepaidMobile (AMXCAPreDualCoreXT) / OperationID RESETVLR
 *
 * Nota: Por defecto usamos el mismo $numero como Context.
 *       Si necesitas un Context distinto, ajusta $context aquí.
 */
function generarXML($user, $pass, $numero) {
    // Escapes seguros en UTF-8
    $user_esc    = htmlspecialchars($user, ENT_QUOTES, 'UTF-8');
    $pass_esc    = htmlspecialchars($pass, ENT_QUOTES, 'UTF-8');
    $msisdn_esc  = htmlspecialchars($numero, ENT_QUOTES, 'UTF-8');

    // Contexto: si deseas otro contenido, modifícalo aquí
    $context     = $numero;
    $context_esc = htmlspecialchars($context, ENT_QUOTES, 'UTF-8');

    return '<?xml version="1.0" encoding="UTF-8"?>'
    . '<S:Envelope xmlns:S="http://schemas.xmlsoap.org/soap/envelope/">'
    . '  <S:Header>'
    . '    <wsse:Security xmlns:wsse="http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-wssecurity-secext-1.0.xsd">'
    . '      <wsse:UsernameToken>'
    . '        <wsse:Username>' . $user_esc . '</wsse:Username>'
    . '        <wsse:Password>' . $pass_esc . '</wsse:Password>'
    . '      </wsse:UsernameToken>'
    . '    </wsse:Security>'
    . '    <Context xmlns="http://schemas.ericsson.com/cai3g1.2/">' . $context_esc . '</Context>'
    . '  </S:Header>'
    . '  <S:Body>'
    . '    <ns2:Set xmlns:ns2="http://schemas.ericsson.com/cai3g1.2/" xmlns:ns3="http://schemas.ericsson.com/ma/CA/AMXCAPreDualCoreXT/" xmlns:ns4="http://schemas.ericsson.com/async/" xmlns:ns5="http://www.w3.org/2005/08/addressing">'
    . '      <ns2:MOType>PrepaidMobile@http://schemas.ericsson.com/ma/CA/AMXCAPreDualCoreXT/</ns2:MOType>'
    . '      <ns2:MOId>'
    . '        <ns3:msisdn>' . $msisdn_esc . '</ns3:msisdn>'
    . '      </ns2:MOId>'
    . '      <ns2:MOAttributes>'
    . '        <ns3:SetPrepaidMobile msisdn="' . $msisdn_esc . '">'
    . '          <ns3:OperationID>RESETVLR</ns3:OperationID>'
    . '          <ns3:msisdn>' . $msisdn_esc . '</ns3:msisdn>'
    . '        </ns3:SetPrepaidMobile>'
    . '      </ns2:MOAttributes>'
    . '    </ns2:Set>'
    . '  </S:Body>'
    . '</S:Envelope>';
}

// Función para enviar solicitud SOAP
function enviarXML($url, $xml) {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_HTTPHEADER, array(
        "Content-Type: text/xml; charset=UTF-8",
        "Content-Length: " . strlen($xml)
    ));
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $xml);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);

    $response = curl_exec($ch);
    if (curl_errno($ch)) {
        $response = "❌ cURL Error: " . curl_error($ch);
    }
    curl_close($ch);
    return $response;
}

// Procesar solicitud POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $usuario    = isset($_POST['usuario']) ? trim($_POST['usuario']) : '';
    $contrasena = isset($_POST['contrasena']) ? trim($_POST['contrasena']) : '';
    $pais       = isset($_POST['pais']) ? trim($_POST['pais']) : 'Guatemala';
    
    // Validación del delay con valores predefinidos
    $delay = isset($_POST['delay']) ? intval($_POST['delay']) : 3000;
    $allowed_delays = array(1000, 2000, 3000, 5000);
    if (!in_array($delay, $allowed_delays, true)) {
        $delay = 3000; // Valor por defecto si no es válido
    }
    
    $endpoint   = isset($_POST['endpoint']) ? trim($_POST['endpoint']) : '';

    if (!is_dir('logs')) mkdir('logs', 0755, true);
    $logFile = 'logs/log_' . date('Ymd_His') . '.txt';
    $log = fopen($logFile, 'w');

    $total = 0; $enviados = 0; $omitidos = 0; $errores = 0;

    if (isset($_FILES['archivo']) && $_FILES['archivo']['error'] === 0) {
        $archivo = $_FILES['archivo']['tmp_name'];
        $datos = array_map('str_getcsv', file($archivo));
        $primeraFila = array_map('trim', $datos[0]);

        if (count($primeraFila) === 1 && is_numeric($primeraFila[0])) {
            $sinEncabezado = true;
            $indice_numero = 0;
        } else {
            $encabezado = array_map('strtolower', $primeraFila);
            $indice_numero = false;
            foreach ($encabezado as $i => $col) {
                if (in_array($col, array('numero', 'macaddress', 'msisdn'))) {
                    $indice_numero = $i;
                    break;
                }
            }
            if ($indice_numero === false) {
                enviarMensaje('❌ No se encontró ninguna columna válida (numero, macaddress o msisdn).');
                fclose($log);
                exit;
            }
            array_shift($datos);
        }

        @unlink("detener.txt");
        @unlink("pausar.txt");

        enviarMensaje('🔄 Inicio: ' . date('Y-m-d H:i:s'));
        enviarMensaje('🌍 País: ' . $pais);
        enviarMensaje('📍 Endpoint: ' . $endpoint);
        enviarMensaje('👤 Usuario: ' . $usuario);
        enviarMensaje('🕒 Delay: ' . $delay . ' ms');
        enviarMensaje('');

        fwrite($log, timestamp() . " Inicio del envío\n");
        fwrite($log, "País: $pais\nEndpoint: $endpoint\nUsuario: $usuario\nDelay: {$delay} ms\n\n");

        $numRegistros = count($datos);
        actualizarProgreso(0, 0, $numRegistros);

        for ($i = 0; $i < $numRegistros; $i++) {
            if (file_exists("detener.txt")) {
                enviarMensaje('🛑 Envío detenido por el usuario');
                fwrite($log, timestamp() . " Proceso detenido manualmente\n");
                break;
            }
            while (file_exists("pausar.txt")) {
                enviarMensaje('⏸ Envío pausado...');
                sleep(1);
            }

            $fila = $datos[$i];
            $total++;

            if (!isset($fila[$indice_numero])) {
                enviarMensaje("⚠️ [$i] Saltado: número no definido");
                fwrite($log, timestamp() . " [$i] Saltado: número no definido\n");
                $omitidos++;
                continue;
            }

            $numero = trim($fila[$indice_numero]);
            if ($numero === '') {
                enviarMensaje("⚠️ [$i] Saltado: número vacío");
                fwrite($log, timestamp() . " [$i] Saltado: número vacío\n");
                $omitidos++;
                continue;
            }

            $xml = generarXML($usuario, $contrasena, $numero);
            fwrite($log, timestamp() . " [$i] XML generado:\n" . $xml . "\n\n");

            enviarMensaje('➡️ [' . $i . '] Enviando número: msisdn=' . $numero . ' - ' . timestamp());

            $inicio = microtime(true);
            $respuesta = enviarXML($endpoint, $xml);
            $duracion = round(microtime(true) - $inicio, 2);

            if (strpos($respuesta, 'Fault') !== false || strpos($respuesta, 'error') !== false) {
                $errores++;
                enviarMensaje('❌ [' . $i . '] Error en respuesta - ' . timestamp());
                fwrite($log, timestamp() . " [$i] Error en respuesta\n$respuesta\n\n");
            } else {
                $enviados++;
                enviarMensaje('✅ [' . $i . '] Envío exitoso - Duración: ' . $duracion . 's - ' . timestamp());
                fwrite($log, timestamp() . " [$i] Envío exitoso - Duración: {$duracion}s\n\n");
            }

            fwrite($log, "----------------------------------------\n\n");

            $progreso = round((($i+1) / $numRegistros) * 100);
            actualizarProgreso($progreso, $enviados, $numRegistros);

            usleep($delay * 1000);
        }

        enviarMensaje("\n🎯 Resumen:");
        enviarMensaje("📄 Total registros: " . $total);
        enviarMensaje("📤 Enviados OK: " . $enviados);
        enviarMensaje("⚠️ Omitidos: " . $omitidos);
        enviarMensaje("❌ Errores: " . $errores);
        enviarMensaje("🕓 Fin: " . date('Y-m-d H:i:s'));
        enviarMensaje('📁 <a href="' . $logFile . '" target="_blank">Descargar log completo</a>');

        fwrite($log, timestamp() . " Resumen del proceso:\n");
        fwrite($log, "Total registros: $total\n");
        fwrite($log, "Enviados exitosos: $enviados\n");
        fwrite($log, "Registros omitidos: $omitidos\n");
        fwrite($log, "Errores detectados: $errores\n");
        fwrite($log, timestamp() . " Proceso finalizado\n");
        fclose($log);

        echo "<script>"
           . "if(parent && parent.finalizarBarra) parent.finalizarBarra();"
           . "if(parent && parent.actualizarLogFileName) parent.actualizarLogFileName('$logFile');"
           . "</script>";
    } else {
        enviarMensaje('❌ Error al subir el archivo');
        echo "<script>if(parent && parent.showToast) parent.showToast('Error al subir el archivo', 'error');</script>";
    }
}

ob_flush();
flush();
exit;
?>
