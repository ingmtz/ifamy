<?php
 defined('BASEPATH') OR exit('No direct script access allowed');
/** HUS-only adapter. Source tables retained; no TAG source participates in HUS reports. */
class Pits_hus_model extends CI_Model {
    private const HU_NOT_FOUND = 'HU not found / HU no encontrado.';
    private function q($sql, $args=array()) {
        $q=$this->db->query($sql,$args);
        if($q===false) throw new RuntimeException('Database operation failed');
        return $q;
    }
    private function now() { return date('Y-m-d H:i:s'); }
    private function rows($sql,$args=array()) { return $this->q($sql,$args)->result_array(); }
    public function event($action,$outcome,$hu,$uid,$cid,$detail) {
        $this->q('INSERT INTO pits_hu_events(hu,user_id,action,outcome,correlation,detail,created_at) VALUES(?,?,?,?,?,?,?)',
            array($hu,$uid,$action,$outcome,$cid,json_encode($detail,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$this->now()));
    }
    private function begin($exclusive=false) {
        if(!$this->db->trans_begin()) throw new RuntimeException('Cannot start transaction');
        $this->q('SELECT id FROM pits_inventory_lock WHERE id=1 '.($exclusive?'FOR UPDATE':'LOCK IN SHARE MODE'));
    }
    private function commit() {
        if(!$this->db->trans_status() || !$this->db->trans_commit()) throw new RuntimeException('Cannot confirm transaction');
    }
    public function details($hu) {
        return $this->rows("SELECT h.tag AS HU,h.itemcode AS `Item Code`,COALESCE(NULLIF(h.description,''),m.description,'') AS Description,h.Id,
            h.qty AS Quantity,COALESCE(m.cost_price,0) AS `Unit Price USD`,h.qty*COALESCE(m.cost_price,0) AS `Amount USD`,
            h.warehouse AS WAREHOUSE,h.area AS AREA,COALESCE(h.area_description,'') AS `Area Description`,h.location AS Location,
            COALESCE(h.status,'Pending') AS Status,h.batch AS Batch,h.uom AS UOM
            FROM hus h LEFT JOIN (SELECT itemcode,MAX(description) description,MAX(type) type,MAX(cost_price) cost_price FROM masterdata GROUP BY itemcode) m ON m.itemcode=h.itemcode
            WHERE h.tag=? ORDER BY h.Id",array($hu));
    }
    public function inspect($hu) {
        $rows=$this->details($hu);
        if(!$rows) throw new DomainException(self::HU_NOT_FOUND);
        $header=$this->q('SELECT * FROM pits_hu_captures WHERE hu=?',array($hu))->row_array();
        return array('rows'=>$rows,'capture'=>$header?:null,'revision'=>hash('sha256',json_encode($rows)));
    }
    public function capture($hu,$location,$uid,$cid) {
        try {
            $this->begin();
            $locs=$this->rows('SELECT DISTINCT wh FROM locations WHERE location=?',array($location));
            if(!$locs) throw new DomainException('Location not found / Locación no encontrada.');
            // Indexed row lock precedes state check. Concurrent requests serialize on the SAME HU.
            $items=$this->rows('SELECT Id,tag,status,qty,warehouse FROM hus WHERE tag=? ORDER BY Id FOR UPDATE',array($hu));
            if(!$items) throw new DomainException(self::HU_NOT_FOUND);
            $hu=$items[0]['tag']; // Persist the canonical imported identifier, not scanner casing.
            $warehouses=array_values(array_unique(array_column($locs,'wh')));
            if(count($warehouses)>1) {
                $matching=array_values(array_intersect($warehouses,array_unique(array_column($items,'warehouse'))));
                if(count($matching)!==1)throw new DomainException('Location is ambiguous for this HU; verify imported warehouse/location data.');
                $warehouse=$matching[0];
            } else $warehouse=$warehouses[0];
            if(mb_strlen($location)>50)throw new DomainException('Captured location exceeds the supported 50 characters.');

            foreach($items as $item) {
                if($item['status']==='Used') throw new UnexpectedValueException('HU already captured / HU ya capturado.');
                if($item['status']!==null && $item['status']!=='' && $item['status']!=='Pending') throw new DomainException('HU has an ineligible status.');
            }
            if($this->q('SELECT hu FROM pits_hu_captures WHERE hu=?',array($hu))->num_rows()) throw new UnexpectedValueException('HU already captured / HU ya capturado.');
            $this->q('INSERT INTO pits_hu_captures(hu,location,warehouse,user_id,captured_at,correlation) VALUES(?,?,?,?,?,?)',array($hu,$location,$warehouse,$uid,$this->now(),$cid));
            $this->q("UPDATE hus SET status='Used',location=?,iduser=?,datetimecaptured=? WHERE tag=?",array($location,$uid,$this->now(),$hu));
            if($this->db->affected_rows()!==count($items)) throw new RuntimeException('Incomplete HU update');
            $snapshot=$this->details($hu);
            if(count($snapshot)!==count($items))throw new RuntimeException('Incomplete capture snapshot');
            $this->event('capture','committed',$hu,$uid,$cid,array(
                'partidas'=>count($items),'location'=>$location,'warehouse'=>$warehouse,'rows'=>$snapshot
            ));
            $this->commit();
            return array('hu'=>$hu,'partidas'=>count($items),'message'=>'HU saved / HU guardado.','correlation'=>$cid);
        } catch(Throwable $e) {
            $this->db->trans_rollback();
            try { $this->event('capture',$e instanceof UnexpectedValueException?'duplicate':'rejected',$hu,$uid,$cid,array('location'=>$location,'reason'=>($e instanceof DomainException || $e instanceof UnexpectedValueException)?$e->getMessage():'Persistence failed')); }
            catch(Throwable $logError) { log_message('error','HUS '.$cid.' capture rejected; database log unavailable'); }
            throw $e;
        }
    }
    public function audit($hu,$warehouse,$location,$result,$notes,$uid,$cid,$expected) {
        try {
            $this->begin();
            $this->q('SELECT Id FROM hus WHERE tag=? ORDER BY Id FOR UPDATE',array($hu));
            $data=$this->inspect($hu);
            if(!hash_equals($data['revision'],$expected))throw new UnexpectedValueException('HU content changed; inspect again before auditing.');
            if(!$this->q('SELECT Id FROM locations WHERE location=? AND wh=?',array($location,$warehouse))->num_rows()) throw new DomainException('Storage/location not found.');
            $this->q('INSERT INTO pits_hu_audits(hu,warehouse,location,result,observations,user_id,created_at,snapshot) VALUES(?,?,?,?,?,?,?,?)',
                array($hu,$warehouse,$location,$result,$notes,$uid,$this->now(),json_encode($data['rows'],JSON_UNESCAPED_UNICODE)));
            $this->event('audit','committed',$hu,$uid,$cid,array('result'=>$result));
            $this->commit();
            return array('message'=>'Audit recorded. Capture was NOT changed / Auditoría guardada sin modificar captura.');
        } catch(Throwable $e) { $this->db->trans_rollback(); throw $e; }
    }
    public function correct($id,$qty,$itemcode,$reason,$expected,$uid,$cid) {
        try {
            $this->begin();
            $before=$this->q('SELECT * FROM hus WHERE Id=? FOR UPDATE',array($id))->row_array();
            if(!$before || $before['status']!=='Used') throw new DomainException('Captured detail not found.');
            if(!hash_equals(hash('sha256',json_encode($before)),$expected)) throw new UnexpectedValueException('Record changed; reload before editing.');
            if(!$this->q('SELECT Id FROM masterdata WHERE itemcode=?',array($itemcode))->num_rows()) throw new DomainException('Item Code not found in masterdata.');
            if($itemcode===$before['itemcode']) {
                $this->q('UPDATE hus SET qty=? WHERE Id=?',array($qty,$id));
            } else {
                $this->q('UPDATE hus SET qty=?,itemcode=?,description=NULL WHERE Id=?',array($qty,$itemcode,$id));
            }
            $after=$this->q('SELECT * FROM hus WHERE Id=?',array($id))->row_array();
            $this->q('INSERT INTO pits_hu_corrections(hu,detail_id,user_id,reason,before_value,after_value,created_at) VALUES(?,?,?,?,?,?,?)',
                array($before['tag'],$id,$uid,$reason,json_encode($before),json_encode($after),$this->now()));
            $this->q('UPDATE pits_hu_captures SET revision=revision+1 WHERE hu=?',array($before['tag']));
            $this->event('correction','committed',$before['tag'],$uid,$cid,array('detail_id'=>$id,'reason'=>$reason));
            $this->commit();
            return array('message'=>'Correction saved with history / Corrección guardada con historial.');
        } catch(Throwable $e) { $this->db->trans_rollback(); throw $e; }
    }
    public function editable($id) {
        $row=$this->q('SELECT * FROM hus WHERE Id=?',array($id))->row_array();
        if(!$row) throw new DomainException('Detail not found.');
        return array('row'=>$row,'revision'=>hash('sha256',json_encode($row)));
    }
    private function itemVariation() {
        return $this->rows("SELECT i.itemcode AS `Item Code`,COALESCE(m.description,'') AS Description,
            COALESCE(p.onhand,0) AS `On Hand`,COALESCE(m.cost_price,0) AS `Unit Price USD`,
            COALESCE(p.onhand,0)*COALESCE(m.cost_price,0) AS `On Hand USD`,COALESCE(c.counted,0) AS Counted,
            COALESCE(c.counted,0)*COALESCE(m.cost_price,0) AS `Counted USD`,
            COALESCE(c.counted,0)-COALESCE(p.onhand,0) AS Variation,
            (COALESCE(c.counted,0)-COALESCE(p.onhand,0))*COALESCE(m.cost_price,0) AS `Variation USD`,
            ABS(COALESCE(c.counted,0)-COALESCE(p.onhand,0)) AS `Absolute Variation`,
            ABS((COALESCE(c.counted,0)-COALESCE(p.onhand,0))*COALESCE(m.cost_price,0)) AS `Absolute Variation USD`
            FROM (SELECT itemcode FROM masterdata UNION SELECT itemcode FROM perpetuo UNION SELECT itemcode FROM hus WHERE status='Used') i
            LEFT JOIN (SELECT itemcode,MAX(description) description,MAX(type) type,MAX(cost_price) cost_price FROM masterdata GROUP BY itemcode) m ON m.itemcode=i.itemcode
            LEFT JOIN (SELECT itemcode,SUM(onhand) onhand FROM perpetuo GROUP BY itemcode) p ON p.itemcode=i.itemcode
            LEFT JOIN (SELECT itemcode,SUM(qty) counted FROM hus WHERE status='Used' GROUP BY itemcode) c ON c.itemcode=i.itemcode
            WHERE i.itemcode IS NOT NULL ORDER BY i.itemcode");
    }
    private function variationReport() {
        $columns = array(
            'Storage location'=>'Storage location', 'HU'=>'HU', 'Location'=>'Location',
            'Item Code'=>'Item code', 'Description'=>'Description', 'Unit Price USD'=>'Unit price USD',
            'On Hand'=>'Quantity', 'On Hand USD'=>'Extended USD',
            'Counted'=>'Quantity', 'Counted USD'=>'Extended USD',
            'Variation'=>'Quantity', 'Variation USD'=>'Extended USD',
            'Absolute Variation'=>'ABS Qty', 'Absolute Variation USD'=>'ABS Extended'
        );
        $groups = array('On Hand USD'=>'Carga', 'Counted USD'=>'Contado',
            'Variation USD'=>'Var', 'Absolute Variation USD'=>'Var ABS');

        // The imported quantities remain available even after a correction changes a captured item.
        $entries = $this->rows("WITH entries AS (
            SELECT COALESCE(NULLIF(TRIM(hu),''),'') COLLATE utf8mb4_0900_ai_ci AS hu,
                   material COLLATE utf8mb4_0900_ai_ci AS itemcode, wh, location,
                   material_description AS description, qty, cost_price AS imported_cost, 0 AS counted
            FROM rawdata WHERE NULLIF(TRIM(material),'') IS NOT NULL
            UNION ALL
            SELECT CONVERT(COALESCE(NULLIF(TRIM(tag),''),'') USING utf8mb4) COLLATE utf8mb4_0900_ai_ci,
                   CONVERT(itemcode USING utf8mb4) COLLATE utf8mb4_0900_ai_ci,
                   warehouse, location, description, qty, NULL, 1
            FROM hus WHERE status='Used' AND NULLIF(TRIM(itemcode),'') IS NOT NULL
            UNION ALL
            SELECT '', CONVERT(p.itemcode USING utf8mb4) COLLATE utf8mb4_0900_ai_ci,
                   NULL, NULL, NULL, p.onhand, NULL, 0
            FROM perpetuo p WHERE NULLIF(TRIM(p.itemcode),'') IS NOT NULL AND NOT EXISTS (
                SELECT 1 FROM rawdata r WHERE r.material=CONVERT(p.itemcode USING utf8mb4) COLLATE utf8mb4_0900_ai_ci
            )
        )
        SELECT e.*, DENSE_RANK() OVER (ORDER BY e.hu,e.itemcode) AS row_id,
               DENSE_RANK() OVER (ORDER BY e.hu) AS hu_id,
               m.description AS master_description, COALESCE(m.cost_price,e.imported_cost,0) AS cost_price,
               c.location AS scanned_location
        FROM entries e
        LEFT JOIN (SELECT itemcode,MAX(description) description,MAX(cost_price) cost_price
                   FROM masterdata GROUP BY itemcode) m ON m.itemcode=CONVERT(e.itemcode USING latin1)
        LEFT JOIN pits_hu_captures c ON c.hu=CONVERT(e.hu USING utf8mb3) COLLATE utf8mb3_general_ci
        ORDER BY e.itemcode,e.hu,e.counted");

        $lines = array();
        $legacyLocations = array();
        foreach ($entries as $entry) {
            $id = $entry['row_id'];
            if (!isset($lines[$id])) {
                $lines[$id] = array(
                    'HU'=>$entry['hu'], 'Item Code'=>$entry['itemcode'],
                    'Description'=>$entry['master_description'] ?: ($entry['description'] ?? ''),
                    'Unit Price USD'=>(float)$entry['cost_price'], 'On Hand'=>0.0, 'Counted'=>0.0,
                    'warehouses'=>array(), 'counted_warehouses'=>array(), 'locations'=>array(),
                    'scanned_location'=>$entry['scanned_location'], 'hu_id'=>$entry['hu_id']
                );
            }
            $line = &$lines[$id];
            $line[$entry['counted'] ? 'Counted' : 'On Hand'] += (float)$entry['qty'];
            if ($entry['wh'] !== null && $entry['wh'] !== '') {
                $line[$entry['counted'] ? 'counted_warehouses' : 'warehouses'][$entry['wh']] = true;
            }
            if ($entry['location'] !== null && $entry['location'] !== '') {
                if ($entry['counted'] && $entry['hu'] !== '') {
                    $legacyLocations[$entry['hu_id']][$entry['location']] = true;
                } else {
                    $line['locations'][$entry['location']] = true;
                }
            }
            unset($line);
        }

        $rows = array();
        $totals = array_fill_keys(array_keys($groups),0.0);
        foreach ($lines as $line) {
            $warehouses = array_keys($line['warehouses'] ?: $line['counted_warehouses']);
            $locations = array_keys($legacyLocations[$line['hu_id']] ?? $line['locations']);
            sort($warehouses, SORT_STRING);
            sort($locations, SORT_STRING);
            $line['Storage location'] = implode(' / ', $warehouses);
            $scanned = $line['scanned_location'];
            $line['Location'] = $scanned !== null && $scanned !== '' ? $scanned : implode(' / ', $locations);
            $line['Variation'] = $line['Counted'] - $line['On Hand'];
            foreach (array('On Hand','Counted','Variation') as $key) {
                $line[$key.' USD'] = $line[$key] * $line['Unit Price USD'];
            }
            $line['Absolute Variation'] = abs($line['Variation']);
            $line['Absolute Variation USD'] = abs($line['Variation USD']);
            foreach ($totals as $key=>$total) $totals[$key] = $total + $line[$key];
            $rows[] = array_replace(array_fill_keys(array_keys($columns),''),array_intersect_key($line,$columns));
        }
        return array('rows'=>$rows,'totals'=>$totals,'columns'=>$columns,'groups'=>$groups,
            'round'=>true,'numeric'=>array_slice(array_keys($columns),5));
    }
    public function report($kind) {
        if($kind==='variation') return $this->variationReport();
        if($kind==='unknown-hus') {
            $rows = $this->rows("SELECT e.hu AS HU,
                JSON_UNQUOTE(JSON_EXTRACT(e.detail,'$.location')) AS Location,
                u.name AS Usuario,e.created_at AS `Fecha y hora`,e.correlation AS Referencia
                FROM pits_hu_events e LEFT JOIN users u ON u.Id=e.user_id
                WHERE e.action='capture' AND e.outcome='rejected' AND e.hu IS NOT NULL
                AND CASE WHEN JSON_VALID(e.detail)
                    THEN JSON_UNQUOTE(JSON_EXTRACT(e.detail,'$.reason')) END=?
                ORDER BY e.id DESC", array(self::HU_NOT_FOUND));
            $keys = array('HU','Location','Usuario','Fecha y hora','Referencia');
            return array('rows'=>$rows,'totals'=>null,'columns'=>array_combine($keys,$keys),
                'round'=>false,'numeric'=>array());
        }
        if($kind==='progress') {
            $areaDescription="CASE WHEN a.wh IS NOT NULL THEN a.description WHEN w.description_count=1 THEN w.description WHEN COALESCE(w.description_count,0)=0 THEN s.area_description END";
            $units=$this->rows("SELECT h.tag HU,GROUP_CONCAT(DISTINCT h.itemcode ORDER BY h.itemcode SEPARATOR ' / ') `Item Code`,
              GROUP_CONCAT(DISTINCT COALESCE(h.description,'') ORDER BY h.description SEPARATOR ' / ') Description,
              GROUP_CONCAT(DISTINCT h.warehouse ORDER BY h.warehouse SEPARATOR ' / ') WAREHOUSE,
              GROUP_CONCAT(DISTINCT h.area ORDER BY h.area SEPARATOR ' / ') AREA,
              COALESCE(GROUP_CONCAT(DISTINCT $areaDescription ORDER BY $areaDescription SEPARATOR ' / '),'Sin descripción importada') `Area Description`,
              MIN(CASE WHEN h.status='Used' THEN 1 ELSE 0 END) captured
              FROM hus h LEFT JOIN (
                SELECT wh,area,GROUP_CONCAT(DISTINCT NULLIF(TRIM(area_description),'') ORDER BY TRIM(area_description) SEPARATOR ' / ') description
                FROM locations GROUP BY wh,area
              ) a ON a.wh=h.warehouse AND a.area=h.area
              LEFT JOIN (
                SELECT wh,MIN(NULLIF(TRIM(area_description),'')) description,
                  COUNT(DISTINCT NULLIF(TRIM(area_description),'')) description_count
                FROM locations GROUP BY wh
              ) w ON w.wh=h.warehouse
              LEFT JOIN pits_location_summary s ON s.wh=CONVERT(h.warehouse USING utf8mb3) COLLATE utf8mb3_general_ci
              WHERE h.tag IS NOT NULL AND TRIM(h.tag)<>'' AND COALESCE(h.status,'')<>'Voided' GROUP BY h.tag");
            $groups=array();$tot=array('WAREHOUSE'=>'TOTAL','AREA'=>'','Area Description'=>'','HUs'=>0,'Captured'=>0,'Pending'=>0);
            foreach($units as $u) {
                $key=json_encode(array($u['WAREHOUSE'],$u['AREA'],$u['Area Description']));
                if(!isset($groups[$key])) $groups[$key]=array('WAREHOUSE'=>$u['WAREHOUSE'],'AREA'=>$u['AREA'],'Area Description'=>$u['Area Description'],'HUs'=>0,'Captured'=>0,'Pending'=>0);
                foreach(array('HUs'=>1,'Captured'=>(int)$u['captured'],'Pending'=>1-(int)$u['captured']) as $k=>$v) { $groups[$key][$k]+=$v;$tot[$k]+=$v; }
            }
            foreach($units as &$unit){$unit['Status']=(int)$unit['captured']?'Captured':'Pending';unset($unit['captured']);}unset($unit);
            return array('rows'=>array_values($groups),'units'=>$units,'totals'=>$tot,'round'=>false,'numeric'=>array());
        }
        if($kind==='total') $rows=$this->rows("SELECT h.tag HU,h.itemcode `Item Code`,COALESCE(NULLIF(h.description,''),m.description,'') Description,h.Id,h.qty Quantity,
            COALESCE(m.cost_price,0) `Unit Price USD`,h.qty*COALESCE(m.cost_price,0) `Amount USD`,h.warehouse WAREHOUSE,h.area AREA,
            COALESCE(h.area_description,'') `Area Description`,h.location Location,h.datetimecaptured `Captured At`,u.name `Captured By`,COALESCE(a.audit_count,0) `Audit counter`
            FROM hus h LEFT JOIN (SELECT itemcode,MAX(description) description,MAX(type) type,MAX(cost_price) cost_price FROM masterdata GROUP BY itemcode) m ON m.itemcode=h.itemcode
            LEFT JOIN (SELECT hu,COUNT(*) audit_count FROM pits_hu_audits GROUP BY hu) a
              ON a.hu=CONVERT(h.tag USING utf8mb3) COLLATE utf8mb3_general_ci
            LEFT JOIN users u ON u.Id=h.iduser WHERE h.status='Used' ORDER BY h.tag,h.Id");
        elseif($kind==='audit') $rows=$this->rows('SELECT a.id,a.hu HU,a.warehouse WAREHOUSE,a.location Location,a.result Result,a.observations Observations,u.name Auditor,a.created_at Date,a.snapshot Content FROM pits_hu_audits a LEFT JOIN users u ON u.Id=a.user_id ORDER BY a.id DESC');
        elseif($kind==='history') {
            $rows=$this->rows('SELECT c.id,c.hu HU,c.detail_id Detail,u.name Administrator,c.reason Reason,c.before_value BeforeValue,c.after_value AfterValue,c.created_at Date FROM pits_hu_corrections c LEFT JOIN users u ON u.Id=c.user_id ORDER BY c.id DESC');
            foreach($rows as &$row) {
                foreach(array('BeforeValue','AfterValue') as $field) {
                    $value=json_decode($row[$field],true);
                    if(!is_array($value)) {
                        $row[$field]='Detalle histórico no disponible.';
                        continue;
                    }
                    unset($value['openbox']);
                    $row[$field]=json_encode($value,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
                }
            }
            unset($row);
        }
        elseif($kind==='logs') {
            $rows=$this->rows('SELECT e.id,e.hu HU,u.name User,e.action Action,e.outcome Result,e.correlation Correlation,e.detail Detail,e.created_at Date FROM pits_hu_events e LEFT JOIN users u ON u.Id=e.user_id ORDER BY e.id DESC');
            foreach($rows as &$row) {
                if($row['Action']!=='capture' || $row['Result']!=='committed')continue;
                $detail=json_decode($row['Detail'],true);
                if(!isset($detail['rows'])) {
                    $detail['historical_note']='Captura histórica sin detalle original de partidas.';
                    $row['Detail']=json_encode($detail,JSON_UNESCAPED_UNICODE);
                }
            }
            unset($row);
        }
        elseif($kind==='typeraw') {
            $map=$this->rows("SELECT material,GROUP_CONCAT(DISTINCT type_raw ORDER BY type_raw SEPARATOR ' / ') type_raw FROM rawtype GROUP BY material");
            $types=array_column($map,'type_raw','material');$group=array();
            foreach($this->itemVariation() as $r) {
                $t=isset($types[$r['Item Code']])?$types[$r['Item Code']]:'Unclassified';
                if(!isset($group[$t])) $group[$t]=array('Type Raw'=>$t,'On Hand USD'=>0,'Counted USD'=>0,'Variation USD'=>0);
                foreach(array('On Hand USD','Counted USD','Variation USD') as $k) $group[$t][$k]+=(float)$r[$k];
            }
            $rows=array_values($group);
        } else throw new DomainException('Report not found.');
        return array('rows'=>$rows,'totals'=>null,'round'=>false,'numeric'=>array());
    }
    public function importRows($kind,$records,$uid,$cid,$locationSummary=array()) {
        try {
            $this->begin(true);
            if($kind==='inventory') {
                // Imports refresh reference data; preserve ALL captured detail rows unchanged.
                $captured=array_column($this->rows("SELECT DISTINCT tag FROM hus WHERE status='Used'"),'tag');
                $protected=array_fill_keys($captured,true);
                $incoming=array();foreach($records as $r) $incoming[$r['hu']]=true;
                foreach($captured as $hu) if(!isset($incoming[$hu])) throw new DomainException('Import omits captured HU '.$hu.'. Existing captures were not changed.');
                $this->q('DELETE FROM rawdata');$this->q('DELETE FROM masterdata');$this->q('DELETE FROM perpetuo');
                if($captured) $this->q('DELETE FROM hus WHERE tag NOT IN ('.implode(',',array_fill(0,count($captured),'?')).') OR tag IS NULL',$captured);
                else $this->q('DELETE FROM hus');
                $master=array();$perpetuo=array();
                foreach($records as $r) {
                    $this->insert('rawdata',array_intersect_key($r,array_flip(array('hu','material','material_description','batch','qty','um','location','wh','cost_price','area'))));
                    $master[$r['material']]=array('itemcode'=>$r['material'],'description'=>$r['material_description'],'cost_price'=>$r['cost_price'],'uom'=>$r['um']);
                    if(!isset($perpetuo[$r['material']])) $perpetuo[$r['material']]=0;
                    $perpetuo[$r['material']]+=(float)$r['qty'];
                    if($r['hu']!=='' && !isset($protected[$r['hu']])) $this->insert('hus',array('tag'=>$r['hu'],'itemcode'=>$r['material'],'qty'=>$r['qty'],'warehouse'=>$r['wh'],'area'=>$r['area'],'description'=>$r['material_description'],'area_description'=>$r['area_description'],'uom'=>$r['um'],'batch'=>$r['batch'],'location'=>$r['location'],'plant'=>'Unknown','printcounter'=>0,'auditcounter'=>0));
                }
                foreach($master as $r) $this->insert('masterdata',$r);
                foreach($perpetuo as $item=>$qty) $this->insert('perpetuo',array('itemcode'=>$item,'onhand'=>$qty));
            } elseif($kind==='locations' || $kind==='rawtype') {
                $table=$kind==='locations'?'locations':'rawtype';$this->q('DELETE FROM '.$table);
                foreach($records as $r) $this->insert($table,$r);
                if($kind==='locations') {
                    $this->q('DELETE FROM pits_location_summary');
                    foreach($locationSummary as $r) $this->insert('pits_location_summary',$r);
                }
            } else throw new DomainException('Invalid import type.');
            $this->event('import','committed',null,$uid,$cid,array('kind'=>$kind,'rows'=>count($records)));
            $this->commit();
            return array('message'=>count($records).' rows imported atomically / filas importadas. Existing captures preserved.');
        } catch(Throwable $e) { $this->db->trans_rollback(); throw $e; }
    }
    private function insert($table,$data) {
        if(!$this->db->insert($table,$data)) throw new RuntimeException('Import insert failed');
    }
}
