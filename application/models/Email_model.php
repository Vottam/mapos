<?php

class Email_model extends CI_Model
{
    public function __construct()
    {
        parent::__construct();

        $helper = APPPATH . 'helpers/email_fence_helper.php';
        if (is_file($helper)) {
            require_once $helper;
        }
    }

    /**
     * Fila de e-mails da listagem v5: os mesmos filtros em listar() e
     * contar(), sem expor o corpo da mensagem na tela.
     *
     * @param  array{status?: string}  $filtros
     */
    public function listar(array $filtros, int $limite, int $offset): array
    {
        $this->aplicarFiltros($filtros);

        return $this->db
            ->order_by('id', 'desc')
            ->limit($limite, max(0, $offset))
            ->get()
            ->result();
    }

    public function contar(array $filtros): int
    {
        $this->aplicarFiltros($filtros);

        return (int) $this->db->count_all_results();
    }

    private function aplicarFiltros(array $filtros): void
    {
        $this->db->from('email_queue');

        if (($filtros['status'] ?? '') !== '') {
            $this->db->where('status', $filtros['status']);
        }
    }

    public function get($table, $fields, $where = '', $perpage = 0, $start = 0, $one = false, $array = 'array')
    {
        $this->db->select($fields);
        $this->db->from($table);
        $this->db->order_by('id', 'desc');
        $this->db->limit($perpage, $start);
        if ($where) {
            $this->db->where($where);
        }

        $query = $this->db->get();

        $result = ! $one ? $query->result() : $query->row();

        return $result;
    }

    public function getById($id)
    {
        $this->db->where('id', $id);
        $this->db->limit(1);

        return $this->db->get('email_queue')->row();
    }

    public function add($table, $data)
    {
        if ($table === 'email_queue') {
            log_message('error', 'MapOS email_queue insertion rejected; use Email_delivery_service.');
            return false;
        }
        $this->db->insert($table, $data);
        return $this->db->affected_rows() == '1';
    }

    public function enqueueEvent(array $data): bool
    {
        log_message('error', 'MapOS email_queue insertion rejected; immediate delivery only.');
        return false;
    }

    public function delete($table, $fieldID, $ID)
    {
        $this->db->where($fieldID, $ID);
        $this->db->delete($table);
        if ($this->db->affected_rows() == '1') {
            return true;
        }

        return false;
    }

    public function count($table)
    {
        return $this->db->count_all($table);
    }
}
