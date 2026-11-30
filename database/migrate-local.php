<?php
if(PHP_SAPI!=='cli')exit(1);

define('BASEPATH',dirname(__DIR__).'/system/');
define('APPPATH',dirname(__DIR__).'/application/');
require APPPATH.'config/database.php';
$target=$db['default'];
if($target['hostname']!=='127.0.0.1' || $target['database']!=='pits_dev_batch_local_20261127') {
    throw new RuntimeException('Expected the local Wamp development database.');
}

mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$admin=new mysqli('127.0.0.1','root',getenv('PITS_LOCAL_SQL_ADMIN_PASSWORD')?:'',$target['database']);
$checkColumn=function()use($admin) {
    return $admin->query("SELECT column_type AS column_type,is_nullable AS is_nullable FROM information_schema.columns
        WHERE table_schema=DATABASE() AND table_name='locations' AND column_name='area_description'")->fetch_assoc();
};
if(!$checkColumn())$admin->query(file_get_contents(__DIR__.'/batch-002.sql'));
$column=$checkColumn();
if($column['column_type']!=='varchar(200)' || $column['is_nullable']!=='YES') {
    throw new RuntimeException('Unexpected location descriptions schema.');
}
echo 'batch-002: locations.area_description VARCHAR(200) NULL verified.',PHP_EOL;
$admin->query(file_get_contents(__DIR__.'/batch-003.sql'));
$columns=$admin->query("SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_KEY, COLLATION_NAME
    FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='pits_location_summary'
    ORDER BY ORDINAL_POSITION")->fetch_all(MYSQLI_NUM);
$engine=$admin->query("SELECT ENGINE FROM information_schema.TABLES
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='pits_location_summary'")->fetch_row()[0];
if($columns!==array(
    array('wh','varchar(200)','NO','PRI','utf8mb3_general_ci'),
    array('area_description','varchar(200)','NO','','utf8mb3_general_ci')
) || $engine!=='InnoDB') {
    throw new RuntimeException('Unexpected location summary schema.');
}
echo 'batch-003: pits_location_summary verified.',PHP_EOL;
