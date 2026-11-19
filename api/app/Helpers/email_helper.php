<?php 

use CodeIgniter\Email\Email;

if (! function_exists('addFiles')) {
    function addFiles($objemail, $files) {
        if (is_null($files)) { return; }
        if (is_array($files[0])) {   
            foreach($files as $file) {
                $objemail->attach($file["content"], 'attachment', $file["name"], $file["type"]);
            }
        } else { 
            $objemail->attach($files["content"], 'attachment', $files["name"], $files["type"]);
        }
    }
}


if (! function_exists('sendEmail'))
{

    function sendEmail($thisobj, $title, $body, $to, $cc = null, $bcc = "notificacionesgruposanisidro@gmail.com", $config = null, $files = null, $from = null) {
        if (is_null($config)) {
            $config = array('protocol' => 'smtp', 'SMTPHost' => 'mail.sanisidrosa.com', 'SMTPCrypto' => 'tls',
                'SMTPPort' => 587, 'SMTPUser' => 'no-responder@sanisidrosa.com', 'SMTPPass' => 'p@ssw0rd01...',
                'mailType' => 'html', 'charset' => 'utf-8', 'CRLF' => "\r\n", 'newline' => "\r\n"
            );
        }
        
        //$email =  new Email($config);  //->load->library("email", $config); $thisobj->email->to($to);
        $email = service('email');
        $email->initialize($config);
        $email->setFrom($from == null ? 'no-responder@sanisidrosa.com' : $from, 'NOTIFICACIONES GRUPO SAN ISIDRO');
        $email->setTo($to);
        
        if (!is_null($cc)) { $email->setCC($cc); }
        if (!is_null($bcc)) { $email->setBCC($bcc); }
        $email->setSubject($title);
        $email->setMessage($body);
        //$thisobj->email->bcc("notificacionesgruposanisidro@gmail.com");
        addFiles($email, $files);
        //$thisobj->load->library('encryption');
        $email->send();
    }
}