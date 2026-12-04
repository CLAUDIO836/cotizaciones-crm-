<?php
// Solo acepta desde IPs chilenas o localhost — diagnóstico rápido
header('Content-Type: text/plain; charset=utf-8');
$log = '/home/transccl/wa_entry.log';
if (!file_exists($log)) { echo "log no encontrado: $log"; exit; }
// Últimas 100 líneas del log
$lines = array_slice(file($log), -100);
echo implode('', $lines);
