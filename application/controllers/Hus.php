<?php
 defined('BASEPATH') OR exit('No direct script access allowed');
/** Explicit HUS entry points; legacy TAG/Openbox endpoints are not routed in this variant. */
class Hus extends CI_Controller {
    private $user;
    public function __construct() {
        parent::__construct();date_default_timezone_set('America/Mexico_City');
        $this->load->model('pits_hus_model','hus_model');
        $id=$this->session->userdata('hus_user_id');
        $this->user=$id?$this->db->select('Id,name,username,idprofile')->where(array('Id'=>$id,'active'=>1))->get('users')->row_array():null;
        $this->output->set_header('Cache-Control: no-store');
        $this->output->set_header('X-Content-Type-Options: nosniff');
        $this->output->set_header('X-Frame-Options: SAMEORIGIN');
    }
    private function json($data,$code=200) { $this->output->set_status_header($code)->set_content_type('application/json')->set_output(json_encode($data,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE)); }
    private function requireUser($roles=array(1,2,3)) {
        if(!$this->user) { $this->json(array('ok'=>false,'message'=>'Please sign in / Inicia sesión.'),401);return false; }
        if(!in_array((int)$this->user['idprofile'],$roles,true)) { $this->json(array('ok'=>false,'message'=>'Access denied / Acceso denegado.'),403);return false; }
        return true;
    }
    private function post() {
        if($this->input->method()!=='post') { $this->json(array('ok'=>false,'message'=>'POST required.'),405);return false; } return true;
    }
    private function field($key,$max=200) {
        $v=$this->input->post($key);if(!is_string($v)) throw new DomainException('Missing field: '.$key);
        $v=trim($v);if($v==='' || mb_strlen($v)>$max || preg_match('/[\x00-\x1f]/',$v)) throw new DomainException('Invalid field: '.$key);
        return $v;
    }
    private function operation($fn) {
        $cid=bin2hex(random_bytes(12));
        // Release PHP session lock: concurrency must be enforced by DB, not hidden by a browser session.
        if(session_status()===PHP_SESSION_ACTIVE) session_write_close();
        try { $this->json(array('ok'=>true,'data'=>$fn($cid),'correlation'=>$cid)); }
        catch(DomainException $e) { $this->json(array('ok'=>false,'message'=>$e->getMessage(),'correlation'=>$cid),422); }
        catch(UnexpectedValueException $e) { $this->json(array('ok'=>false,'message'=>$e->getMessage(),'correlation'=>$cid),409); }
        catch(Throwable $e) { log_message('error','HUS '.$cid.' '.$e->getMessage()); $this->json(array('ok'=>false,'message'=>'Operation not confirmed. Check its status before retrying / Operación no confirmada; consulta el estado antes de reintentar.','correlation'=>$cid),500); }
    }
    public function index() {
        if(!$this->user) { redirect('login');return; }
        redirect((int)$this->user['idprofile']===2?'capture':'reports/variation');
    }
    public function login() {
        if($this->user) { $this->index();return; }
        $error='';
        if($this->input->method()==='post') {
            $username=$this->input->post('username');$password=$this->input->post('password');
            $u=is_string($username)?$this->db->where(array('username'=>trim($username),'active'=>1))->get('users')->row_array():null;
            $valid=false;
            if($u && is_string($password)) {
                $info=password_get_info($u['password']);
                $valid=!empty($info['algo'])?password_verify($password,$u['password']):hash_equals((string)$u['password'],$password);
            }
            if($valid && in_array((int)$u['idprofile'],array(1,2,3),true)) {
                $this->session->sess_regenerate(true);$this->session->set_userdata('hus_user_id',(int)$u['Id']);
                redirect((int)$u['idprofile']===2?'capture':'reports/variation');return;
            }
            $error='Incorrect username or password / Usuario o contraseña incorrectos.';
        }
        $this->load->view('hus_login',array('error'=>$error));
    }
    public function logout() { if(!$this->post())return;$this->session->sess_destroy();redirect('login'); }
    public function screen($page='capture') {
        if(!$this->user) { redirect('login');return; }
        $roles=$page==='capture'?array(1,2,3):array(1,3);
        if($page==='import' || $page==='logs' || $page==='history') $roles=array(3);
        if(!$this->requireUser($roles))return;
        $this->load->view('hus_app',array('page'=>$page,'user'=>$this->user));
    }
    public function userCatalog($action='list', $id=null) {
        if (!$this->user) {
            if ($this->input->method() === 'get') {
                redirect('login');
                return;
            }
            $this->requireUser(array(3));
            return;
        }
        if (!$this->requireUser(array(3))) return;

        $method = $this->input->method();
        if (!in_array($method, array('get', 'post'), true)
            || ($action === 'list' && $method !== 'get')
            || ($action === 'deactivate' && $method !== 'post')) {
            $this->output->set_header('Allow: ' . ($action === 'list' ? 'GET' : ($action === 'deactivate' ? 'POST' : 'GET, POST')));
            show_error('Método no permitido.', 405);
            return;
        }

        $this->load->model('pits_users_model', 'catalog');
        $profiles = array(1 => 'Analista', 2 => 'Capturista', 3 => 'Administrador');
        $actorId = (string)$this->user['Id'];
        $account = $id === null ? null : $this->catalog->activeUser($id);
        if ($id !== null && !$account) {
            show_404();
            return;
        }
        $form = $account ?: array('name' => '', 'username' => '', 'idprofile' => 2);
        $error = '';
        if ($method === 'post') {
            try {
                if ($action === 'deactivate' && $this->input->post('confirm') !== '1') {
                    throw new DomainException('Confirma la desactivación de la cuenta.');
                }
                $data = array();
                if ($action !== 'deactivate') {
                    foreach (array('name', 'username', 'idprofile') as $key) {
                        $value = $this->input->post($key);
                        $form[$key] = is_string($value) ? trim($value) : '';
                    }
                    foreach (array('name' => 'Nombre', 'username' => 'Usuario') as $key => $label) {
                        if ($form[$key] === '' || mb_strlen($form[$key]) > 200
                            || !preg_match('/^[^\x00-\x1F\x7F]+$/u', $form[$key])) {
                            throw new DomainException($label . ': introduce de 1 a 200 caracteres válidos.');
                        }
                        $data[$key] = $form[$key];
                    }
                    if (!in_array($form['idprofile'], array('1', '2', '3'), true)) {
                        throw new DomainException('Selecciona un perfil válido.');
                    }
                    $data['idprofile'] = (int)$form['idprofile'];
                    $password = $this->input->post('password');
                    if ($action === 'new' || ($password !== '' && $password !== null)) {
                        if (!is_string($password) || strlen($password) < 8 || strlen($password) > 72
                            || strpos($password, "\0") !== false) {
                            throw new DomainException('La contraseña debe tener entre 8 y 72 bytes.');
                        }
                        $data['password'] = password_hash($password, PASSWORD_BCRYPT);
                        if (!$data['password']) {
                            throw new RuntimeException('User password hashing failed.');
                        }
                    }
                }

                $result = $this->catalog->withWriteLock(function () use ($actorId, $account, $action, $data) {
                    $actor = $this->catalog->activeUser($actorId);
                    if (!$actor || (int)$actor['idprofile'] !== 3) return 403;
                    $targetId = $account ? (string)$account['Id'] : null;
                    if ($targetId !== null && !$this->catalog->activeUser($targetId)) return 404;
                    if ($targetId === $actorId && ($action === 'deactivate' || $data['idprofile'] !== 3)) {
                        throw new DomainException('No puedes desactivar tu cuenta ni quitarle el perfil de administrador.');
                    }
                    if ($action === 'deactivate') {
                        $this->catalog->deactivate($targetId);
                    } else {
                        $this->catalog->save($targetId, $data);
                    }
                    return 200;
                });
                if ($result !== 200) {
                    show_error($result === 403 ? 'Acceso denegado.' : 'La cuenta ya no está activa.', $result);
                    return;
                }
                $messages = array('new' => 'Cuenta creada.', 'edit' => 'Cuenta actualizada.', 'deactivate' => 'Cuenta desactivada.');
                $this->session->set_flashdata('user_catalog_message', $messages[$action]);
                redirect('users', 'location', 303);
                return;
            } catch (DomainException $e) {
                $this->output->set_status_header(422);
                $error = $e->getMessage();
            } catch (UnexpectedValueException $e) {
                $this->output->set_status_header(409);
                $error = $e->getMessage();
            } catch (Throwable $e) {
                log_message('error', 'User catalog write failed: ' . $e->getMessage());
                $this->output->set_status_header(500);
                $error = 'No se pudo confirmar el cambio. Revisa el catálogo antes de reintentar.';
            }
        }

        $this->load->view('hus_app', array(
            'page' => 'users',
            'user' => $this->user,
            'userCatalog' => array(
                'action' => $action === 'deactivate' ? 'edit' : $action,
                'profiles' => $profiles,
                'accounts' => $action === 'list' ? $this->catalog->activeUsers() : array(),
                'account' => $account,
                'form' => $form,
                'error' => $error,
                'message' => $this->session->flashdata('user_catalog_message'),
            ),
        ));
    }

    public function lookup() {
        if(!$this->requireUser() || !$this->post())return;
        $this->operation(function($cid){ return $this->hus_model->inspect($this->field('hu',20)); });
    }
    public function checklocation() {
        if(!$this->requireUser() || !$this->post())return;
        $this->operation(function($cid){
            $rows=$this->db->select('wh,location')->where('location',$this->field('location',200))->get('locations')->result_array();
            $wh=array_unique(array_column($rows,'wh'));
            if(!$rows) throw new DomainException('Location not found / Locación no encontrada.');
            return array('location'=>$rows[0]['location'],'warehouse'=>implode(' / ',$wh));
        });
    }
    public function capture() {
        if(!$this->requireUser() || !$this->post())return;
        $this->operation(function($cid){ return $this->hus_model->capture($this->field('hu',20),$this->field('location',200),(int)$this->user['Id'],$cid); });
    }
    public function audit() {
        if(!$this->requireUser(array(1,3)) || !$this->post())return;
        $this->operation(function($cid){
            $result=$this->field('result',3);if(!in_array($result,array('Yes','No'),true))throw new DomainException('Choose Yes or No.');
            $notes=$this->input->post('observations');if(!is_string($notes) || mb_strlen($notes)>4000)throw new DomainException('Invalid observations.');
            return $this->hus_model->audit($this->field('hu',20),$this->field('warehouse',200),$this->field('location',200),$result,$notes,(int)$this->user['Id'],$cid,$this->field('revision',64));
        });
    }
    public function editable() {
        if(!$this->requireUser(array(3)) || !$this->post())return;
        $this->operation(function($cid){ return $this->hus_model->editable($this->field('id',20)); });
    }
    public function correct() {
        if(!$this->requireUser(array(3)) || !$this->post())return;
        $this->operation(function($cid){
            $qty=$this->field('qty',40);if(!is_numeric($qty) || !is_finite((float)$qty) || (float)$qty<0 || (float)$qty>1e14)throw new DomainException('Invalid quantity.');
            return $this->hus_model->correct($this->field('id',20),$qty,$this->field('itemcode',50),$this->field('reason',500),$this->field('revision',64),(int)$this->user['Id'],$cid);
        });
    }
    public function schedule() {
        $write=$this->input->method()==='post';
        if(!$this->requireUser($write?array(3):array(1,3)))return;
        if($write && !$this->post())return;
        $this->operation(function($cid)use($write){
            $keys=array('starttime','endtime','startbreak','endbreak');
            if($write){
                $data=array();
                foreach($keys as $key){$value=$this->field($key,5);if(!preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D',$value))throw new DomainException('Invalid schedule time.');$data[$key]=$value;}
                $data['break']=$this->field('break',1);if(!in_array($data['break'],array('0','1'),true))throw new DomainException('Invalid break.');
                if($data['starttime']>=$data['endtime'])throw new DomainException('End must be after start.');
                if($data['break']==='1' && !($data['starttime']<=$data['startbreak'] && $data['startbreak']<$data['endbreak'] && $data['endbreak']<$data['endtime']))throw new DomainException('Break must be inside the schedule.');
                if(!$this->db->where('Id',1)->update('config',$data))throw new RuntimeException('Schedule not saved.');
            }
            $row=$this->db->select('starttime,endtime,startbreak,endbreak,break')->where('Id',1)->get('config')->row_array();
            if(!$row)throw new DomainException('Schedule not configured.');
            foreach($keys as $key)$row[$key]=substr($row[$key],0,5);
            return $row;
        });
    }
    public function report($kind='variation') {
        $roles=in_array($kind,array('logs','history'),true)?array(3):array(1,3);
        if(!$this->requireUser($roles))return;
        $this->operation(function($cid)use($kind){return $this->hus_model->report($kind);});
    }
    public function export($kind='variation') {
        $roles=in_array($kind,array('logs','history'),true)?array(3):array(1,3);
        if(!$this->requireUser($roles))return;
        try {
            $report=$this->hus_model->report($kind);
            $this->load->library('excel');$book=new PHPExcel();$sheet=$book->getActiveSheet();$sheet->setTitle(substr('HUS '.$kind,0,31));
            $columns=$report['columns'] ?? null;
            $keys=$columns ? array_keys($columns) : ($report['rows'] ? array_keys($report['rows'][0]) : ($report['totals'] ? array_keys($report['totals']) : array('No records')));
            $headerRow=$kind==='variation'?3:1;
            foreach($keys as $i=>$key) {
                $sheet->setCellValueExplicitByColumnAndRow($i,$headerRow,$columns[$key]??$key,PHPExcel_Cell_DataType::TYPE_STRING);
                if(isset($report['groups'][$key])) {
                    $label=$report['groups'][$key];
                    $sheet->setCellValueExplicitByColumnAndRow($i-1,1,$label,PHPExcel_Cell_DataType::TYPE_STRING);
                    $sheet->setCellValueExplicitByColumnAndRow($i,1,$label,PHPExcel_Cell_DataType::TYPE_STRING);
                    $sheet->setCellValueExplicitByColumnAndRow($i,2,$report['totals'][$key],PHPExcel_Cell_DataType::TYPE_NUMERIC);
                    $sheet->getStyleByColumnAndRow($i,2)->getNumberFormat()
                        ->setFormatCode(PHPExcel_Style_NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1);
                }
            }
            $rows=$report['rows'];
            if($kind!=='variation' && $report['totals'])$rows[]=$report['totals'];
            if($kind==='variation' && $rows) {
                foreach($keys as $i=>$key) {
                    if(substr($key,-4)===' USD') {
                        $column=PHPExcel_Cell::stringFromColumnIndex($i);
                        $range=$column.($headerRow+1).':'.$column.($headerRow+count($rows));
                        $sheet->getStyle($range)
                            ->getNumberFormat()->setFormatCode(PHPExcel_Style_NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1);
                    }
                }
            }
            if($kind==='logs') {
                $detailSheet=$book->createSheet();
                $detailSheet->setTitle('Capture detail');
                $detailRow=1;
                foreach($rows as &$row) {
                    if($row['Action']!=='capture' || $row['Result']!=='committed')continue;
                    $event=json_decode($row['Detail'],true);
                    if(empty($event['rows']))continue;
                    foreach($event['rows'] as $part) {
                        $part=array('Correlation'=>$row['Correlation'])+$part;
                        if($detailRow===1) {
                            foreach(array_keys($part) as $i=>$key)
                                $detailSheet->setCellValueExplicitByColumnAndRow($i,$detailRow,$key,PHPExcel_Cell_DataType::TYPE_STRING);
                            $detailRow++;
                        }
                        foreach(array_values($part) as $i=>$value)
                            $detailSheet->setCellValueExplicitByColumnAndRow($i,$detailRow,(string)$value,PHPExcel_Cell_DataType::TYPE_STRING);
                        $detailRow++;
                    }
                    unset($event['rows']);
                    $row['Detail']=json_encode($event,JSON_UNESCAPED_UNICODE);
                }
                unset($row);
            }

            foreach($rows as $n=>$row) foreach($keys as $i=>$key) {
                $v=isset($row[$key])?$row[$key]:'';
                if($kind==='variation' && in_array($key,$report['numeric'],true)) {
                    $value=substr($key,-4)===' USD'?$v:ceil($v);
                    $sheet->setCellValueExplicitByColumnAndRow($i,$n+$headerRow+1,$value,PHPExcel_Cell_DataType::TYPE_NUMERIC);
                    continue;
                }
                // Explicit strings preserve leading zeros, identifiers and neutralize Excel formula injection.
                $sheet->setCellValueExplicitByColumnAndRow($i,$n+$headerRow+1,(string)$v,PHPExcel_Cell_DataType::TYPE_STRING);
            }
            if(isset($report['units']) && $report['units']) {
                $detail=$book->createSheet();$detail->setTitle('HUs');$keys=array_keys($report['units'][0]);
                foreach($keys as $i=>$key)$detail->setCellValueExplicitByColumnAndRow($i,1,$key,PHPExcel_Cell_DataType::TYPE_STRING);
                foreach($report['units'] as $n=>$row)foreach($keys as $i=>$key)$detail->setCellValueExplicitByColumnAndRow($i,$n+2,(string)$row[$key],PHPExcel_Cell_DataType::TYPE_STRING);
            }
            $this->output->set_header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');header('Content-Disposition: attachment; filename="PITS-HUS-'.$kind.'.xlsx"');
            $writer=new PHPExcel_Writer_Excel2007($book);$writer->save('php://output');
        } catch(Throwable $e) { log_message('error','HUS export '.$e->getMessage());$this->json(array('ok'=>false,'message'=>'Export failed.'),500); }
    }
    public function importfile() {
        if(!$this->requireUser(array(3)) || !$this->post())return;
        $this->operation(function($cid){
            $kind=$this->field('kind',20);
            if(!in_array($kind,array('inventory','locations','rawtype'),true))throw new DomainException('Invalid import type.');
            if(!isset($_FILES['file']) || $_FILES['file']['error']!==UPLOAD_ERR_OK || $_FILES['file']['size']>20*1024*1024 || strtolower(pathinfo($_FILES['file']['name'],PATHINFO_EXTENSION))!=='xlsx')throw new DomainException('Choose an XLSX file, maximum 20 MB.');
            $this->load->library('hus_import');$records=$this->hus_import->parse($_FILES['file']['tmp_name'],$kind,$locationSummary);
            return $this->hus_model->importRows($kind,$records,(int)$this->user['Id'],$cid,$locationSummary);
        });
    }
    public function missing() { show_404(); }
}
