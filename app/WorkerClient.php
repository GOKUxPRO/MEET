<?php
class WorkerClient {
  private string $base;
  public function __construct(string $base) {
    $this->base = rtrim($base, '/');
  }
  public function request(string $method, string $path, $body = null, string $token = ''): array {
    $ch = curl_init($this->base . $path);
    $headers = ['Accept: application/json'];
    if ($token !== '') $headers[] = 'x-cpab-token: ' . $token;
    curl_setopt_array($ch, [
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_TIMEOUT => 240,
      CURLOPT_CUSTOMREQUEST => strtoupper($method),
    ]);
    if ($body !== null && strtoupper($method) !== 'GET') {
      $headers[] = 'Content-Type: application/json';
      curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    $res = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($res === false) return ['ok' => false, 'reason' => 'Worker unreachable: ' . $err];
    $j = json_decode($res, true);
    if (!is_array($j)) return ['ok' => false, 'reason' => 'Worker invalid JSON', 'status' => $code];
    return $j;
  }
}
