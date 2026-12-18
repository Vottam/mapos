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
            if (! function_exists('mapos_email_external_delivery_forbidden') || mapos_email_external_delivery_forbidden()) {
                log_message('error', 'STAGING email fence: enfileiramento externo bloqueado antes do INSERT em email_queue.');
                return false;
            }

            $headers = json_decode((string) ($data['headers'] ?? ''), true);
            $headers = is_array($headers) ? $headers : [];
            $to = trim((string) ($data['to'] ?? ''));
            if (! filter_var($to, FILTER_VALIDATE_EMAIL)) return false;
            $source = (string) ($data['source'] ?? 'transactional');
            if (! in_array($source, ['transactional', 'manual', 'portal'], true)) return false;
            $key = (string) ($data['idempotency_key'] ?? '');
            if ($key === '') {
                $key = hash('sha256', $source . "\0" . strtolower($to) . "\0" . (string) ($data['date'] ?? '') . "\0" . hash('sha256', (string) ($data['message'] ?? '')));
            }
            $messageId = (string) ($data['message_id'] ?? '<mapos-' . substr($key, 0, 32) . '@queue.invalid>');
            $data += ['source'=>$source,'idempotency_key'=>$key,'message_id'=>$messageId,'created_at'=>date('Y-m-d H:i:s'),'os_id'=>$data['os_id']??null,'event'=>$data['event']??null];
            return $this->enqueueGenerationRow($data,$headers,$to,$source,$key,$messageId);
        }

        $this->db->insert($table, $data);
        return $this->db->affected_rows() == '1';
    }

    private function enqueueGenerationRow(array $data, array $headers, string $to, string $source, string $key, string $messageId): bool
    {
        if (! $this->db->table_exists('email_queue_generations')) return false;
        $generation = $this->db->where('enabled',1)->order_by('id','desc')->limit(1)->get('email_queue_generations')->row();
        if (! $generation) return false;
        $createdAt = (string) ($data['created_at'] ?? date('Y-m-d H:i:s'));
        $headers['Message-ID'] = $messageId;
        $this->db->query('INSERT IGNORE INTO email_queue (`to`,cc,bcc,message,headers,status,date,created_at,message_id,attempts,os_id,event,idempotency_key,source,delivery_state,generation_id,retry_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NULL)',[
            $to,$data['cc']??'',$data['bcc']??'',(string)($data['message']??''),json_encode($headers,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE),$data['status']??'pending',$data['date']??$createdAt,$createdAt,$messageId,0,$data['os_id']??null,$data['event']??null,$key,$source,'queued',(int)$generation->id,
        ]);
        return $this->db->affected_rows()===1;
    }

    public function enqueueEvent(array $data): bool
    {
        if (! function_exists('mapos_email_external_delivery_forbidden') || mapos_email_external_delivery_forbidden()) return false;
        foreach (['idempotency_key','message_id','created_at','event','source'] as $required) {
            if (! isset($data[$required]) || $data[$required] === '') return false;
        }
        if (($data['source'] ?? '') === 'automatic') return false;
        $this->db->query(
            'INSERT IGNORE INTO email_queue (`to`,cc,bcc,message,headers,status,date,created_at,message_id,attempts,os_id,event,idempotency_key,source,delivery_state,generation_id,retry_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [$data['to'],$data['cc']??'',$data['bcc']??'',$data['message'],$data['headers']??'','pending',$data['date']??$data['created_at'],$data['created_at'],$data['message_id'],0,$data['os_id']??null,$data['event'],$data['idempotency_key'],$data['source'],'queued',$data['generation_id']??null,null]
        );
        return $this->db->affected_rows() === 1;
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
