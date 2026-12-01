<?php
/* ==========================================================
   FLUXO - CONFIGURAÇÕES DO SERVIDOR (PHP)

   No XAMPP padrão o MySQL usa o usuário "root" SEM senha.
   Se você definiu uma senha no MySQL, coloque abaixo.
========================================================== */

return [

    // Conexão com o banco (o mesmo que você importou no phpMyAdmin).
    'db' => [
        'host'    => '127.0.0.1',
        'porta'   => 3306,
        'banco'   => 'fluxo',
        'usuario' => 'root',
        'senha'   => '',
    ],

    // true  = ambiente de estudo (localhost): erros mais detalhados e,
    //         se o e-mail não estiver configurado, o link de recuperação
    //         de senha é gravado em api/_emails/recuperacao.log.
    // false = site no ar: nada disso é mostrado.
    'modo_dev' => true,

    // Endereço do site SEM barra no final (ex.: "http://localhost/fluxo").
    // Vazio = descobre sozinho. Em site publicado, preencha.
    'url_base' => '',

    // Regras do negócio (as mesmas do site).
    'taxa_servico'      => 10.00,
    'quantidade_maxima' => 5,

    // Recuperação de senha.
    'recuperacao' => [
        'validade_minutos'    => 30,
        'intervalo_segundos'  => 60,
    ],

    // Envio do e-mail de recuperação de senha. Escolha UMA forma:
    //
    // A) EmailJS (o mesmo serviço que o site já previa). Em emailjs.com,
    //    em "Account > Security", marque "Allow EmailJS API for
    //    non-browser applications" e copie a Private Key (access token).
    //
    // B) mail() do PHP: só funciona se o servidor tiver e-mail configurado
    //    (no XAMPP é preciso configurar o sendmail). Troque 'usar_mail_php'.
    //
    // Sem nenhuma das duas, no modo_dev o link vai para o arquivo de log.
   
    'emailjs' => [
        'service_id'  => 'service_8szmwfr',
        'template_id' => 'template_72qrc7a',
        'public_key'  => 'kHCGkwJe9iy4lvf_h',
        'private_key' => 'RrWaPgamMQ4m5yaZZ-jsv',
    ],

    'usar_mail_php' => false,
    'remetente'     => 'nao-responda@fluxo.local',
];