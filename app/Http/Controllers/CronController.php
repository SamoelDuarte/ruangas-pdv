<?php

namespace App\Http\Controllers;

use App\Models\Campaign;
use App\Models\Carteira;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use Carbon\Carbon;
use App\Models\Contrato;
use App\Models\Device;
use App\Models\Messagen;
use App\Models\Planilha;
use GuzzleHttp\Psr7\Request;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;


class CronController extends Controller
{
    public function enviarPendentes()
    {
        $mensagens = Messagen::where('enviado', false)
            ->where('direcao', 'enviado')
            ->whereHas('pedido', function ($query) {
                $query->where('status_pedido_id', 8);
            })
            ->with(['pedido.cliente', 'device', 'entregador'])
            ->limit(20)
            ->get();


        foreach ($mensagens as $mensagem) {
            // Validação mínima
            if (
                !$mensagem->pedido ||
                !$mensagem->pedido->cliente ||
                !$mensagem->device ||
                !$mensagem->entregador
            ) {
                Log::warning("Mensagem {$mensagem->id} ignorada por falta de dados relacionados.");
                continue;
            }

            $enviado = $this->enviarMensagem($mensagem);

            if ($enviado) {
                $mensagem->enviado = true;
                $mensagem->save();
            }
        }

        return response()->json(['status' => 'ok']);
    }

    private function enviarMensagem(Messagen $mensagem)
    {
        $client = new Client();

        $numero = $mensagem->pedido->cliente->telefone;
        $nomeEntregador = $mensagem->entregador->nome;
        $textoOriginal = $mensagem->messagem;

        // Monta a mensagem formatada com quebras de linha
        $mensagemFormatada = "Mensagem Entregador ({$nomeEntregador})\n{$textoOriginal}";

        $headers = [
            'Content-Type' => 'application/json',
            'apikey' => env('TOKEN_EVOLUTION'),
        ];

        $body = json_encode([
            'number' => '55' . $numero,
            'text' => $mensagemFormatada,
        ]);

        $url = rtrim((string) env('APP_URL_ZAP'), '/') . "/message/sendText/{$mensagem->device->session}";

        $request = new Request('POST', $url, $headers, $body);

        try {
            $response = $client->sendAsync($request)->wait();
            $statusCode = $response->getStatusCode();
            $bodyResponse = $response->getBody()->getContents();

            Log::info("Mensagem ID {$mensagem->id} enviada com status {$statusCode}: {$bodyResponse}");

            return true;
        } catch (\Exception $e) {
            Log::error("Erro ao enviar mensagem ID {$mensagem->id}: " . $e->getMessage());
            return false;
        }
    }

    public function mensagemEmMassa()
    {
        $now = Carbon::now('America/Sao_Paulo');

        $daysOfWeek = [
            0 => 'domingo',
            1 => 'segunda',
            2 => 'terça',
            3 => 'quarta',
            4 => 'quinta',
            5 => 'sexta',
            6 => 'sábado',
        ];
        $dayOfWeek = $daysOfWeek[$now->dayOfWeek];
        $currentTime = $now->format('H:i:s');

        // Verifica horário disponível
        $exists = DB::table('available_slots')
            ->where('day_of_week', $dayOfWeek)
            ->where('start_time', '<=', $currentTime)
            ->where('end_time', '>=', $currentTime)
            ->exists();

        if (!$exists) {
            echo 'Fora de Data de Agendamento: ' . $currentTime;
            return;
        }

        // Pega campanhas ativas com contatos não enviados
        $campaigns = Campaign::where('status', 'play')
            ->with([
                'contactList' => function ($query) {
                    $query->wherePivot('send', false)->limit(1);
                },
                'devices' => function ($query) {
                    $query->where('status', 'open');
                }
            ])
            ->get();

        foreach ($campaigns as $campaign) {
            // Pega todos os contatos não enviados desta campanha
            $contactList = $campaign->contactList()
                ->wherePivot('send', false)
                ->orderBy('contact_list.id', 'asc')
                ->get();

            if ($contactList->isEmpty()) {
                continue;
            }

            // Se a campanha não tiver imagem ou caminho de imagem, pula
            if (!$campaign->imagem || empty($campaign->imagem->caminho)) {
                echo "Campanha {$campaign->id} sem imagem válida, pulando.<br>";
                continue;
            }

            // Filtra apenas contatos com telefone
            $contactList = $contactList->filter(function ($contact) {
                return !empty($contact->phone);
            });

            if ($contactList->isEmpty()) {
                continue;
            }

            // Pega todos os devices disponíveis da campanha que estão no horário
            $availableDevices = [];

            if ($campaign->devices->count() > 0) {
                foreach ($campaign->devices as $device) {
                    if ($device->status !== 'open') {
                        continue;
                    }

                    if ($device->message_count_last_hour > 39) {
                        echo "Device {$device->id} atingiu o limite de mensagens por hora.<br>";
                        continue;
                    }

                    // Converte os intervalos para segundos
                    $startInterval = ($device->start_minutes * 60) + $device->start_seconds;
                    $endInterval = ($device->end_minutes * 60) + $device->end_seconds;

                    // Gera um intervalo aleatório entre start e end
                    $randomInterval = rand($startInterval, $endInterval);

                    // Verifica quanto tempo passou desde o último envio
                    $lastUpdate = Carbon::parse($device->updated_at);
                    $now = Carbon::now();
                    $diffInSeconds = $now->diffInSeconds($lastUpdate);

                    // Se já passou o tempo do intervalo aleatório, adiciona ao array
                    if ($diffInSeconds >= $randomInterval) {
                        $availableDevices[] = $device;
                        echo "Device {$device->id} disponível para envio (última atualização: {$diffInSeconds}s, intervalo sorteado: {$randomInterval}s entre {$startInterval}s e {$endInterval}s).<br>";
                    } else {
                        echo "Device {$device->id} ainda não atingiu o intervalo mínimo (última atualização: {$diffInSeconds}s, precisa esperar: {$randomInterval}s, entre {$startInterval}s e {$endInterval}s).<br>";
                    }
                }
            }

            // Se não encontrou nenhum device disponível, pula para próxima campanha
            if (empty($availableDevices)) {
                echo "Nenhum device disponível dentro do intervalo de tempo para a campanha {$campaign->id}.<br>";
                continue;
            }

            // Primeiro aquece todos os aparelhos disponíveis.
            $availableDevices = $this->warmupDevicesForBatch(
                $availableDevices,
                $campaign->devices
            );

            if (empty($availableDevices)) {
                echo "Nenhum device aquecido disponível para a campanha {$campaign->id}.<br>";
                continue;
            }

            // Somente depois do aquecimento começa o envio aos clientes.
            $selectedContacts = $this->resolveUniqueContactsForBatch(
                $contactList,
                count($availableDevices)
            );

            foreach ($availableDevices as $deviceIndex => $device) {
                // Verifica se ainda tem contatos disponíveis
                if ($deviceIndex >= count($selectedContacts)) {
                    break;
                }

                $contact = $selectedContacts[$deviceIndex];

            

                $normalizedPhone = $this->normalizePhoneNumber($contact->phone);

                if ($normalizedPhone && Cache::has("invalid_whatsapp_number:{$normalizedPhone}")) {
                    $contact->pivot->send = true;
                    $contact->pivot->save();

                    echo "Número {$contact->phone} já foi marcado como inválido no WhatsApp, pulando para o próximo contato.<br>";
                    continue;
                }

                // Preparar os dados para envio
                $imagem = $this->buildPublicMediaUrl($campaign->imagem->caminho);
                $texto = $campaign->texto ?? '';

                if (!$this->mediaFileExists($campaign->imagem->caminho)) {
                    Log::warning('Bulk send aborted: media file not found on server', [
                        'campaign_id' => $campaign->id,
                        'device_id' => $device->id,
                        'image_path' => $campaign->imagem->caminho,
                        'public_url' => $imagem,
                    ]);
                    echo "Arquivo de mídia indisponível para campanha {$campaign->id} via device {$device->id}.<br>";
                    continue;
                }

                $sendOk = $this->sendImage($device->session, $contact->phone, $imagem, $texto);

                if ($sendOk) {
                    // Atualiza o updated_at do device apenas quando a API confirmou aceitação
                    $device->touch();

                    // Marca contato como enviado apenas em sucesso real
                    $contact->pivot->send = true;
                    $contact->pivot->save();

                    echo "Enviado para {$contact->phone} via device {$device->id} <br>";
                } else {
                    echo "Falha ao enviar para {$contact->phone} via device {$device->id} <br>";
                }
            }

            // Já processou este contato, vai para a próxima campanha
            continue;
        }

        echo "Nenhum contato para enviar agora.<br>";
    }



    public function sendImage($session, $phone, $urlImagem, $descricao = '')
    {
        $numero = $this->normalizePhoneNumber($phone);
        if (!$numero) {
            Log::warning('Bulk send aborted: phone invalid for Evolution media message', [
                'session' => $session,
                'phone' => $phone,
            ]);
            return false;
        }

        $mediaInfo = $this->resolveMediaMetadata($urlImagem);
        $client = new \GuzzleHttp\Client([
            'timeout' => 15,
            'connect_timeout' => 10,
            'http_errors' => false,
        ]);
        $url = rtrim((string) env('APP_URL_ZAP'), '/') . "/message/sendMedia/{$session}";

        $headers = [
            'Content-Type' => 'application/json',
            'apikey' => env('TOKEN_EVOLUTION'),
        ];

        $body = json_encode([
            'number' => '55' . $numero,
            'mediatype' => 'image',
            'mimetype' => $mediaInfo['mimetype'],
            'caption' => $descricao,
            'media' => $mediaInfo['media'],
            'fileName' => $mediaInfo['fileName'],
        ]);

        try {
            Log::info("Enviando mensagem para Evolution API", [
                'numero' => '55' . $numero,
                'session' => $session,
                'url' => $url,
                'mimetype' => $mediaInfo['mimetype'],
                'fileName' => $mediaInfo['fileName'],
            ]);

            $request = new \GuzzleHttp\Psr7\Request('POST', $url, $headers, $body);
            $response = $client->sendAsync($request)->wait();

            $statusCode = $response->getStatusCode();
            $responseBody = json_decode((string) $response->getBody(), true);

            Log::info("Resposta da Evolution API", [
                'numero' => '55' . $numero,
                'status' => $statusCode,
                'response' => $responseBody,
                'session' => $session,
            ]);

            if ($statusCode >= 200 && $statusCode < 300) {
                Log::info("Mensagem enviada com sucesso", [
                    'numero' => '55' . $numero,
                    'session' => $session,
                    'responseBody' => $responseBody,
                ]);
                return true;
            }

            if ($this->evolutionNumberDoesNotExist($responseBody)) {
                Cache::put("invalid_whatsapp_number:{$numero}", true, now()->addDays(7));

                Log::warning('Número não existe no WhatsApp para a Evolution API; ignorando envio', [
                    'numero' => '55' . $numero,
                    'session' => $session,
                    'status' => $statusCode,
                    'response' => $responseBody,
                ]);
                return false;
            }

            Log::warning("Resposta inesperada da Evolution API", [
                'numero' => '55' . $numero,
                'status' => $statusCode,
                'response' => $responseBody,
                'session' => $session,
                'payload' => json_decode($body, true),
            ]);
            return false;
        } catch (\Exception $e) {
            Log::error("Erro ao enviar mensagem para Evolution API", [
                'numero' => '55' . $numero,
                'session' => $session,
                'erro' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return false;
        }
    }

    private function normalizePhoneNumber($phone): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $phone);
        if (empty($digits) || strlen($digits) < 10 || strlen($digits) > 15) {
            return null;
        }

        if (str_starts_with($digits, '55')) {
            $digits = substr($digits, 2);
        }

        if (strlen($digits) < 10 || strlen($digits) > 15) {
            return null;
        }

        return $digits;
    }

    private function resolveMediaMetadata(string $urlImagem): array
    {
        $default = [
            'media' => $urlImagem,
            'mimetype' => 'image/jpeg',
            'fileName' => 'imagem.jpg',
        ];

        if (empty($urlImagem)) {
            return $default;
        }

        $path = parse_url($urlImagem, PHP_URL_PATH) ?: $urlImagem;
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        $mimeMap = [
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'bmp' => 'image/bmp',
        ];

        $mimetype = $mimeMap[$extension] ?? 'image/jpeg';
        $fileName = basename($path);
        if (empty($fileName) || strpos($fileName, '.') === false) {
            $fileName = 'imagem.' . ($extension ?: 'jpg');
        }

        return [
            'media' => $urlImagem,
            'mimetype' => $mimetype,
            'fileName' => $fileName,
        ];
    }

    private function buildPublicMediaUrl($imagePath): string
    {
        $imagePath = trim((string) $imagePath);
        if ($imagePath === '') {
            return '';
        }

        if (preg_match('/^https?:\/\//i', $imagePath)) {
            return $imagePath;
        }

        $normalized = '/' . ltrim($imagePath, '/');
        return url($normalized);
    }

    private function mediaFileExists($imagePath): bool
    {
        $imagePath = trim((string) $imagePath);
        if ($imagePath === '') {
            return false;
        }

        $relative = ltrim($imagePath, '/');
        $absolute = public_path($relative);

        return file_exists($absolute);
    }

    private function evolutionNumberDoesNotExist($responseBody): bool
    {
        if (!is_array($responseBody)) {
            return false;
        }

        $message = $responseBody['response']['message'] ?? $responseBody['message'] ?? null;
        if (!is_array($message)) {
            return false;
        }

        foreach ($message as $item) {
            if (!is_array($item)) {
                continue;
            }

            if (($item['exists'] ?? false) === false) {
                return true;
            }
        }

        return false;
    }

    private function resolveUniqueContactsForBatch($contacts, int $neededCount): array
    {
        $items = $contacts->values();

        if ($neededCount <= 0 || $items->isEmpty()) {
            return [];
        }

        $limit = min($neededCount, $items->count());
        return $items->take($limit)->all();
    }

    private function isDeviceWarmed(Device $device)
    {
        return Cache::has("device_warmed:{$device->id}");
    }

    private function markDeviceWarmed(Device $device)
    {
        Cache::put("device_warmed:{$device->id}", true, now()->addMinutes(60));
    }
    /**
 * Aquece todos os aparelhos disponíveis em pares antes de enviar
 * qualquer mensagem da campanha para os clientes.
 */
private function warmupDevicesForBatch(array $devices, $campaignDevices): array
{
    $devices = collect($devices)->values();

    // Aparelhos que continuam aquecidos pelo cache de 60 minutos.
    $ready = $devices
        ->filter(function (Device $device) {
            return $this->isDeviceWarmed($device);
        })
        ->keyBy('id');

    // Somente aparelhos que realmente precisam ser aquecidos.
    $pending = $devices
        ->reject(function (Device $device) {
            return $this->isDeviceWarmed($device);
        })
        ->values();

    while ($pending->isNotEmpty()) {
        /** @var Device $device */
        $device = $pending->shift();

        /** @var Device|null $peer */
        $peer = $pending->shift();

        if ($peer) {
            // Forma pares: 1 com 2, 3 com 4, 5 com 6...
            $warmupOk = $this->warmupDevice(
                $device,
                collect([$peer])
            );

            if ($warmupOk) {
                $ready->put($device->id, $device);
                $ready->put($peer->id, $peer);

                echo "Devices {$device->id} e {$peer->id} aquecidos.<br>";
                continue;
            }

            // Se o aquecimento do par falhar, devolve o segundo
            // aparelho à fila para ele não ficar sem aquecimento.
            $pending->prepend($peer);
        }

        // Usado quando a quantidade é ímpar ou quando um par falha.
        $fallbackPeers = $ready->values()
            ->concat(
                $campaignDevices->where('id', '!=', $device->id)
            )
            ->concat(
                Device::where('status', 'open')
                    ->where('id', '!=', $device->id)
                    ->get()
            )
            ->filter(function (Device $candidate) use ($device) {
                return $candidate->id !== $device->id
                    && !empty($candidate->session)
                    && $this->formatWarmupRecipient($candidate->jid) !== null;
            })
            ->unique('id')
            ->values();

        $warmupOk = $this->warmupDevice($device, $fallbackPeers);

        if ($warmupOk) {
            $ready->put($device->id, $device);
            echo "Device {$device->id} aquecido.<br>";
        } else {
            echo "Falha ao aquecer device {$device->id}, pulando envio.<br>";
        }
    }

    // Mantém a ordem original para entregar um cliente diferente
    // para cada aparelho aquecido.
    return $devices
        ->filter(function (Device $device) use ($ready) {
            return $ready->has($device->id);
        })
        ->values()
        ->all();
}

    private function warmupDevice(Device $device, $devices)
    {
        Log::info("Tentando warmup para device", [
            'device_id' => $device->id,
            'device_session' => $device->session,
            'device_jid' => $device->jid,
            'peer_count' => $devices->count(),
        ]);

        if (empty($device->jid)) {
            Log::warning("Warmup falhou: sender sem JID", ['device_id' => $device->id]);
            return false;
        }

        $peer = $devices->first(function ($candidate) {
            return $this->formatWarmupRecipient($candidate->jid) !== null;
        });

        if (!$peer) {
            Log::warning("Warmup falhou: nenhum peer com JID válido encontrado", [
                'device_id' => $device->id,
                'candidate_ids' => $devices->pluck('id')->all(),
            ]);
            return false;
        }

        $senderRecipient = $this->formatWarmupRecipient($device->jid);
        $peerRecipient = $this->formatWarmupRecipient($peer->jid);

        if (!$senderRecipient || !$peerRecipient) {
            Log::warning("Warmup ignorado: JID inválido em sender ou peer", [
                'sender_id' => $device->id,
                'sender_jid' => $device->jid,
                'peer_id' => $peer->id,
                'peer_jid' => $peer->jid,
                'sender_recipient' => $senderRecipient,
                'peer_recipient' => $peerRecipient,
            ]);
            return false;
        }

        Log::info("Warmup selecionado peer", [
            'sender_id' => $device->id,
            'peer_id' => $peer->id,
            'sender_recipient' => $senderRecipient,
            'peer_recipient' => $peerRecipient,
        ]);

        $warmupMessages = [
            "Olá, estou verificando a conexão antes de começar os envios. Pode responder para validar o chat?",
            "Oi, preciso confirmar que temos uma conversa ativa entre dispositivos antes de enviar as mensagens de campanha.",
            "Teste de conexão: vamos trocar duas mensagens para aquecer o envio e evitar bloqueios."
        ];

        $warmupResponses = [
            "Recebido, validação feita. Estou pronto para enviar.",
            "Tudo certo, a conexão foi aceita e posso continuar.",
            "Conversa estabelecida com sucesso. Pode prosseguir com os envios."
        ];

        $firstText = $warmupMessages[array_rand($warmupMessages)];
        $secondText = $warmupResponses[array_rand($warmupResponses)];

        $sentFirst = $this->sendDeviceText($device->session, $peerRecipient, $firstText);
        if (!$sentFirst) {
            Log::warning("Warmup falhou no primeiro envio", [
                'sender_id' => $device->id,
                'peer_id' => $peer->id,
                'sender_recipient' => $senderRecipient,
                'peer_recipient' => $peerRecipient,
            ]);
            return false;
        }

        $sentSecond = $this->sendDeviceText($peer->session, $senderRecipient, $secondText);
        if (!$sentSecond) {
            Log::warning("Warmup falhou no segundo envio", [
                'sender_id' => $device->id,
                'peer_id' => $peer->id,
                'sender_recipient' => $senderRecipient,
                'peer_recipient' => $peerRecipient,
            ]);
            return false;
        }

        $this->markDeviceWarmed($device);
        $this->markDeviceWarmed($peer);

        Log::info("Warmup concluído", ['sender_id' => $device->id, 'peer_id' => $peer->id]);
        return true;
    }

    private function sendDeviceText($session, $numberOrJid, $text)
    {
        $recipient = $this->formatWarmupRecipient($numberOrJid);
        if (!$recipient) {
            Log::warning("Warmup descartado: destinatário inválido", ['recipient' => $numberOrJid, 'session' => $session]);
            return false;
        }

        $client = new \GuzzleHttp\Client([
            'timeout' => 8,
            'connect_timeout' => 3,
            'http_errors' => false,
        ]);
        $url = rtrim((string) env('APP_URL_ZAP'), '/') . "/message/sendText/{$session}";

        $headers = [
            'Content-Type' => 'application/json',
            'apikey' => env('TOKEN_EVOLUTION'),
        ];

        $body = json_encode([
            'number' => $recipient,
            'text' => $text,
        ]);

        try {
            $request = new \GuzzleHttp\Psr7\Request('POST', $url, $headers, $body);
            $response = $client->sendAsync($request)->wait();
            $statusCode = $response->getStatusCode();
            $responseBody = (string) $response->getBody();

            if ($statusCode >= 200 && $statusCode < 300) {
                Log::info("Warmup enviado com sucesso para {$recipient} via session {$session}", [
                    'response' => $responseBody,
                ]);
                return true;
            }

            Log::warning("Warmup falhou com status inesperado", [
                'session' => $session,
                'recipient' => $recipient,
                'status' => $statusCode,
                'response' => $responseBody,
            ]);
            return false;
        } catch (\Exception $e) {
            Log::error("Erro ao enviar warmup para {$recipient}", [
                'session' => $session,
                'erro' => $e->getMessage(),
            ]);
            return false;
        }
    }

    private function formatWarmupRecipient($numberOrJid)
    {
        $recipient = trim((string) $numberOrJid);

        if (empty($recipient)) {
            return null;
        }

        if (preg_match('/^(\d{10,15})@(s\.whatsapp\.net|c\.us)$/', $recipient, $matches)) {
            $digits = $matches[1];
            if (!str_starts_with($digits, '55')) {
                $digits = '55' . $digits;
            }
            if (strlen($digits) >= 12 && strlen($digits) <= 15) {
                return $digits;
            }
            return null;
        }

        $digits = preg_replace('/[^0-9]/', '', $recipient);
        if (strlen($digits) < 10 || strlen($digits) > 15) {
            return null;
        }

        if (!str_starts_with($digits, '55')) {
            $digits = '55' . $digits;
        }

        if (strlen($digits) < 12 || strlen($digits) > 15) {
            return null;
        }

        return $digits;
    }

    public function verificarMensagensPendentes()
    {
        try {
            // Busca mensagens pendentes com mais de 2 minutos
            $mensagensPendentes = \App\Models\MessageQueue::where('status', 'pending')
                ->where('created_at', '<=', now()->subMinutes(2))
                ->get()
                ->groupBy('device_session'); // Agrupa por dispositivo

            if ($mensagensPendentes->isEmpty()) {
                return response()->json(['status' => 'ok', 'message' => 'Nenhuma mensagem pendente']);
            }

            // Números para notificar
            $numerosNotificar = ['5511992526232', '5511949745807'];

            // Para cada dispositivo
            foreach ($mensagensPendentes as $deviceSession => $mensagens) {
                // Agrupa mensagens por remetente para cada dispositivo
                $mensagensPorRemetente = $mensagens->groupBy('sender_number');

                foreach ($mensagensPorRemetente as $senderNumber => $mensagensDoRemetente) {
                    // Pega a última mensagem deste remetente
                    $ultimaMensagem = $mensagensDoRemetente->sortByDesc('created_at')->first();

                    // Busca informações do dispositivo
                    $deviceInfo = Device::where('session', $deviceSession)->first();
                    $deviceName = $deviceInfo ? ($deviceInfo->name ?: "Dispositivo #" . $deviceInfo->id) : "Dispositivo Desconhecido";

                    // Formata a mensagem
                    $mensagemFormatada = "🚨 *NOVA MENSAGEM PENDENTE* 🚨\n\n";
                    $mensagemFormatada .= "📱 *Número do Cliente:* " . $senderNumber . "\n";
                    $mensagemFormatada .= "📲 *Dispositivo:* " . $deviceName . "\n";
                    $mensagemFormatada .= "💬 *Última Mensagem:* " . $ultimaMensagem->message . "\n";
                    $mensagemFormatada .= "⏰ *Recebida às:* " . $ultimaMensagem->created_at->format('H:i:s') . "\n";
                    $mensagemFormatada .= "📝 *Total de mensagens:* " . $mensagensDoRemetente->count() . "\n\n";

                    // Tenta usar o mesmo dispositivo que recebeu a mensagem
                    $device = Device::where('session', $deviceSession)
                        ->where('status', 'open')
                        ->first();

                    if (!$device) {
                        // Se o dispositivo original não estiver disponível, tenta outro
                        $device = Device::where('status', 'open')->first();
                    }

                    if ($device) {
                        // Envia para cada número de notificação
                        $notificacoesEnviadas = true;
                        foreach ($numerosNotificar as $numero) {
                            if (!$this->enviarNotificacao($device->session, $numero, $mensagemFormatada)) {
                                $notificacoesEnviadas = false;
                                break;
                            }
                        }

                        // Se todas as notificações foram enviadas com sucesso, apaga as mensagens
                        if ($notificacoesEnviadas) {
                            $mensagensDoRemetente->each(function ($mensagem) {
                                $mensagem->delete();
                            });
                            Log::info("Mensagens pendentes deletadas após notificação", [
                                'sender' => $senderNumber,
                                'device' => $deviceSession,
                                'quantidade' => $mensagensDoRemetente->count()
                            ]);
                        }
                    } else {
                        Log::error("Nenhum dispositivo ativo para enviar notificação de pendências");
                    }
                }
            }

            return response()->json([
                'status' => 'ok',
                'message' => 'Notificações enviadas',
                'total_pendentes' => $mensagensPendentes->flatten()->count()
            ]);

        } catch (\Exception $e) {
            Log::error("Erro ao verificar mensagens pendentes: " . $e->getMessage());
            return response()->json(['status' => 'erro', 'message' => $e->getMessage()]);
        }
    }

    private function enviarNotificacao($session, $numero, $mensagem)
    {
        $client = new Client();
        $url = rtrim((string) env('APP_URL_ZAP'), '/') . "/message/sendText/{$session}";

        $headers = [
            'Content-Type' => 'application/json',
            'apikey' => env('TOKEN_EVOLUTION'),
        ];

        $body = json_encode([
            'number' => $numero,
            'text' => $mensagem
        ]);

        try {
            $request = new \GuzzleHttp\Psr7\Request('POST', $url, $headers, $body);
            $response = $client->sendAsync($request)->wait();

            Log::info("Notificação de pendências enviada para {$numero}");
            return true;
        } catch (\Exception $e) {
            Log::error("Erro ao enviar notificação para {$numero}: " . $e->getMessage());
            return false;
        }
    }

    public function atualizarWebhooksDispositivos()
    {
        // Pega todos os dispositivos com sessão ativa
        $devices = Device::whereNotNull('session')
            ->where('status', 'open')
            ->get();

        $client = new Client();
        $sucessos = 0;
        $erros = 0;

        foreach ($devices as $device) {
            try {
                $headers = [
                    'Content-Type' => 'application/json',
                    'apikey' => env('TOKEN_EVOLUTION'),
                ];

                $body = json_encode([
                    'webhook' => [
                        'enabled' => true,
                        'url' => 'https://sistema.ruangas.com.br/webhook',
                        'headers' => [
                            'authorization' => 'Bearer ' . env('TOKEN_EVOLUTION'),
                            'Content-Type' => 'application/json'
                        ],
                        'byEvents' => false,
                        'base64' => false,
                        'events' => [
                            'MESSAGES_UPSERT'
                        ]
                    ]
                ]);

                $url = rtrim((string) env('APP_URL_ZAP'), '/') . "/webhook/set/{$device->session}";
                $request = new \GuzzleHttp\Psr7\Request('POST', $url, $headers, $body);
                $response = $client->sendAsync($request)->wait();

                if ($response->getStatusCode() === 200) {
                    Log::info("Webhook atualizado com sucesso para dispositivo {$device->id} (sessão: {$device->session})");
                    $sucessos++;
                } else {
                    Log::warning("Resposta inesperada ao atualizar webhook do dispositivo {$device->id}: " . $response->getStatusCode());
                    $erros++;
                }

            } catch (\Exception $e) {
                Log::error("Erro ao atualizar webhook do dispositivo {$device->id}: " . $e->getMessage());
                $erros++;
            }
        }

        $mensagem = "Webhooks atualizados: {$sucessos} sucessos, {$erros} erros";
        Log::info($mensagem);

        return response()->json([
            'status' => 'concluido',
            'sucessos' => $sucessos,
            'erros' => $erros,
            'total_dispositivos' => $devices->count(),
            'mensagem' => $mensagem
        ]);
    }

}