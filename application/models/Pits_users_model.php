<?php
defined('BASEPATH') OR exit('No direct script access allowed');

class Pits_users_model extends CI_Model {
    private function checked($result) {
        if ($result === false) {
            throw new RuntimeException('User catalog database operation failed.');
        }
        return $result;
    }

    public function activeUsers() {
        return $this->checked($this->db->select('Id,name,username,idprofile')
            ->where('active', 1)->order_by('name')->order_by('Id')->get('users'))->result_array();
    }

    public function activeUser($id) {
        return $this->checked($this->db->select('Id,name,username,idprofile')
            ->get_where('users', array('Id' => $id, 'active' => 1)))->row_array();
    }

    public function withWriteLock($write) {
        $key = 'pits.users.' . sha1($this->db->database);
        $lock = $this->checked($this->db->query('SELECT GET_LOCK(?, 5) AS acquired', array($key)))->row_array();
        if ((int)$lock['acquired'] !== 1) {
            throw new UnexpectedValueException('El catálogo está ocupado. Intenta de nuevo.');
        }
        try {
            return $write();
        } finally {
            $this->db->query('SELECT RELEASE_LOCK(?)', array($key));
        }
    }

    public function save($id, $data) {
        $this->db->where(array('username' => $data['username'], 'active' => 1));
        if ($id !== null) {
            $this->db->where('Id !=', $id);
        }
        if ($this->checked($this->db->select('Id')->limit(1)->get('users'))->num_rows()) {
            throw new UnexpectedValueException('Ya existe una cuenta activa con ese usuario.');
        }
        if ($id === null) {
            $data['active'] = 1;
            $this->db->set('creationdate', 'NOW()', false);
            $this->checked($this->db->insert('users', $data));
            return;
        }
        $this->checked($this->db->where(array('Id' => $id, 'active' => 1))->update('users', $data));
    }

    public function deactivate($id) {
        $this->checked($this->db->where(array('Id' => $id, 'active' => 1))
            ->update('users', array('active' => 0)));
    }
}
