const inputNome = document.getElementById('device_name');
const btnGerar = document.getElementById('createDeviceBtn');
const qrCard = document.getElementById('qrCard');
const qrExpired = document.getElementById("qr-expired");

let session = '';
let id_device = '';
let conectado = false;

function normalizeQrCodeSource(qrCode) {
    if (typeof qrCode !== 'string' || qrCode.trim() === '') {
        return null;
    }

    const value = qrCode.trim();

    if (/^data:image\/[a-z0-9.+-]+;base64,/i.test(value) ||
        /^https?:\/\//i.test(value) ||
        /^blob:/i.test(value)) {
        return value;
    }

    const compactValue = value.replace(/\s/g, '');

    try {
        const decoded = atob(compactValue);
        const firstBytes = decoded.slice(0, 20);

        if (firstBytes.startsWith('\x89PNG')) {
            return 'data:image/png;base64,' + compactValue;
        }

        if (firstBytes.startsWith('\xFF\xD8\xFF')) {
            return 'data:image/jpeg;base64,' + compactValue;
        }

        if (firstBytes.startsWith('GIF87a') || firstBytes.startsWith('GIF89a')) {
            return 'data:image/gif;base64,' + compactValue;
        }

        if (firstBytes.startsWith('RIFF') && decoded.slice(8, 12) === 'WEBP') {
            return 'data:image/webp;base64,' + compactValue;
        }

        const decodedText = decoded.trimStart().toLowerCase();
        if (decodedText.startsWith('<svg') || decodedText.startsWith('<?xml')) {
            return 'data:image/svg+xml;base64,' + compactValue;
        }
    } catch (error) {
        // Não é uma imagem Base64; pode ser o texto bruto do QR Code.
    }

    return null;
}

function showQrCanvas(canvas, generator, qrImg, onReady) {
    canvas.style.display = 'block';
    canvas.style.width = '300px';
    canvas.style.maxWidth = '90%';
    canvas.style.height = 'auto';
    canvas.style.margin = '20px auto 0';
    canvas.style.padding = '10px';
    canvas.style.background = '#ffffff';
    canvas.style.opacity = '1';

    generator.style.position = 'static';
    generator.style.left = 'auto';
    generator.style.top = 'auto';
    generator.style.width = '100%';
    generator.style.height = 'auto';
    generator.style.display = 'block';
    generator.style.opacity = '1';

    qrImg.style.display = 'none';
    onReady();
}

function renderApiImageAsQr(imageSource, generator, qrImg, onReady) {
    const sourceImage = new Image();

    sourceImage.onload = function () {
        const canvas = document.createElement('canvas');
        const width = sourceImage.naturalWidth || 320;
        const height = sourceImage.naturalHeight || 320;
        canvas.width = width;
        canvas.height = height;

        const context = canvas.getContext('2d', { willReadFrequently: true });
        context.fillStyle = '#ffffff';
        context.fillRect(0, 0, width, height);
        context.drawImage(sourceImage, 0, 0, width, height);

        const imageData = context.getImageData(0, 0, width, height);
        const pixels = imageData.data;
        let darkest = 255;
        let lightest = 0;

        // Mede o contraste real depois de compor transparência sobre branco.
        for (let index = 0; index < pixels.length; index += 4) {
            const alpha = pixels[index + 3] / 255;
            const red = 255 - ((255 - pixels[index]) * alpha);
            const green = 255 - ((255 - pixels[index + 1]) * alpha);
            const blue = 255 - ((255 - pixels[index + 2]) * alpha);
            const luminance = (red * 0.299) + (green * 0.587) + (blue * 0.114);
            darkest = Math.min(darkest, luminance);
            lightest = Math.max(lightest, luminance);
        }

        if (lightest - darkest < 2) {
            showQrError('A Evolution retornou uma imagem de QR Code vazia. Gere novamente.');
            return;
        }

        const threshold = darkest + ((lightest - darkest) * 0.55);

        // Converte o QR esmaecido em preto puro sobre fundo branco.
        for (let index = 0; index < pixels.length; index += 4) {
            const alpha = pixels[index + 3] / 255;
            const red = 255 - ((255 - pixels[index]) * alpha);
            const green = 255 - ((255 - pixels[index + 1]) * alpha);
            const blue = 255 - ((255 - pixels[index + 2]) * alpha);
            const luminance = (red * 0.299) + (green * 0.587) + (blue * 0.114);
            const color = luminance <= threshold ? 0 : 255;

            pixels[index] = color;
            pixels[index + 1] = color;
            pixels[index + 2] = color;
            pixels[index + 3] = 255;
        }

        context.putImageData(imageData, 0, 0);
        generator.innerHTML = '';
        generator.appendChild(canvas);
        showQrCanvas(canvas, generator, qrImg, onReady);
    };

    sourceImage.onerror = function () {
        showQrError('A imagem de QR Code retornada pela Evolution é inválida.');
    };

    sourceImage.src = imageSource;
}

function renderQrCode(qrCode, qrImg, onReady) {
    const imageSource = normalizeQrCodeSource(qrCode);
    const generator = document.getElementById('qr-generator');

    generator.innerHTML = '';
    generator.style.display = 'none';

    if (imageSource) {
        renderApiImageAsQr(imageSource, generator, qrImg, onReady);
        return;
    }

    if (typeof QRCode === 'undefined') {
        showQrError('Não foi possível converter o código retornado pela API em uma imagem.');
        return;
    }

    try {
        new QRCode(generator, {
            text: qrCode,
            width: 320,
            height: 320,
            colorDark: '#000000',
            colorLight: '#ffffff',
            correctLevel: QRCode.CorrectLevel.M
        });
    } catch (error) {
        showQrError('O código retornado pela API não pôde ser convertido em QR Code.');
        return;
    }

    window.setTimeout(function () {
        const generatedImage = generator.querySelector('img');
        const generatedCanvas = generator.querySelector('canvas');

        if (!generatedCanvas) {
            showQrError('O QR Code retornado pela API é inválido. Tente novamente.');
            return;
        }

        // Exibe diretamente o canvas final. Isso elimina qualquer imagem
        // auxiliar transparente criada internamente pelo qrcode.js.
        if (generatedImage) {
            generatedImage.style.display = 'none';
        }

        showQrCanvas(generatedCanvas, generator, qrImg, onReady);
    }, 100);
}

function showQrError(message) {
    const qrImg = document.getElementById('qrcode-img');
    const generator = document.getElementById('qr-generator');
    qrImg.removeAttribute('src');
    qrImg.style.display = 'none';
    generator.innerHTML = '';
    generator.style.display = 'none';
    document.getElementById('qr-timer').style.display = 'none';
    qrExpired.textContent = message;
    qrExpired.style.display = 'block';
    inputNome.disabled = false;
    btnGerar.style.display = 'inline-block';
}

// Definir data e hora atual como padrão para o campo data_ultima_recarga
document.addEventListener('DOMContentLoaded', function() {
    const dataUltimaRecargaInput = document.getElementById('data_ultima_recarga');
    const now = new Date();
    now.setMinutes(now.getMinutes() - now.getTimezoneOffset());
    dataUltimaRecargaInput.value = now.toISOString().slice(0, 16);
});

// Função para validar os intervalos de tempo
function validateTimeIntervals() {
    const startMinutes = parseInt(document.getElementById('start_minutes').value) || 0;
    const startSeconds = parseInt(document.getElementById('start_seconds').value) || 0;
    const endMinutes = parseInt(document.getElementById('end_minutes').value) || 0;
    const endSeconds = parseInt(document.getElementById('end_seconds').value) || 0;

    const startTotal = (startMinutes * 60) + startSeconds;
    const endTotal = (endMinutes * 60) + endSeconds;

    return {
        isValid: startTotal < endTotal,
        startTotal,
        endTotal
    };
}

// Validar todos os campos quando houver mudança
['device_name', 'data_ultima_recarga', 'start_minutes', 'start_seconds', 'end_minutes', 'end_seconds'].forEach(id => {
    document.getElementById(id).addEventListener('input', () => {
        const nome = inputNome.value.trim();
        const dataUltimaRecarga = document.getElementById('data_ultima_recarga').value;
        const timeValidation = validateTimeIntervals();
        
        if (!timeValidation.isValid) {
            document.getElementById('end_minutes').setCustomValidity('O intervalo final deve ser maior que o inicial');
            document.getElementById('end_seconds').setCustomValidity('O intervalo final deve ser maior que o inicial');
        } else {
            document.getElementById('end_minutes').setCustomValidity('');
            document.getElementById('end_seconds').setCustomValidity('');
        }

        btnGerar.disabled = nome.length === 0 || 
                           nome.toLowerCase() === 'zaxio' || 
                           dataUltimaRecarga === '' ||
                           !timeValidation.isValid;
    });
});

btnGerar.addEventListener('click', function () {
    const nome = inputNome.value.trim();
    qrExpired.style.display = "none";
    if (nome === '' || nome.toLowerCase() === 'zaxio') return;

    // Desabilita campo e esconde botão
    inputNome.disabled = true;
    btnGerar.style.display = 'none';

    // Requisição AJAX
    $.ajax({
        url: "/dispositivo/criar",
        type: "POST",
        data: {
            nome: nome,
            data_ultima_recarga: document.getElementById('data_ultima_recarga').value,
            start_minutes: document.getElementById('start_minutes').value,
            start_seconds: document.getElementById('start_seconds').value,
            end_minutes: document.getElementById('end_minutes').value,
            end_seconds: document.getElementById('end_seconds').value,
            _token: $('meta[name="csrf-token"]').attr('content')
        },
        success: function (data) {
            if (typeof data.qrcode !== 'string' || data.qrcode.trim() === '') {
                showQrError('A API não retornou uma imagem de QR Code. Tente gerar novamente.');
                return;
            }

            session = data.session;
            id_device = data.id;
            $('#session_device').val(session);
            $('#id_device').val(id_device);

            const qrImg = document.getElementById('qrcode-img');
            let qrStarted = false;
            const showQrReady = function () {
                if (qrStarted) return;
                qrStarted = true;
                document.getElementById('qr-timer').style.display = 'block';
                qrCard.style.display = 'block';
                startCountdown();
                startVerificacao();
            };

            qrImg.onload = function () {
                qrImg.style.display = 'block';
                showQrReady();
            };
            qrImg.onerror = function () {
                showQrError('O QR Code recebido é inválido. Clique para tentar novamente.');
            };
            renderQrCode(data.qrcode, qrImg, showQrReady);
        },
        error: function (xhr) {
            const message = xhr.responseJSON?.message || 'Não foi possível gerar o QR Code. Tente novamente.';
            showQrError(message);
        }
    });
});

function startCountdown() {
    let countdown = 60;
    const countdownSpan = document.getElementById("countdown");
    const qrTimer = document.getElementById("qr-timer");
   
    const qrcodeImg = document.getElementById("qrcode-img");
    const qrGenerator = document.getElementById("qr-generator");

    // Dá tempo suficiente para abrir o WhatsApp e escanear o QR Code.
    countdownSpan.innerText = countdown;

    const interval = setInterval(() => {
        if (conectado) return clearInterval(interval);
        countdown--;
        countdownSpan.innerText = countdown;

        if (countdown <= 0) {
            clearInterval(interval);
            qrTimer.style.display = "none";
            qrcodeImg.style.display = "none";
            qrGenerator.style.display = "none";
            qrExpired.style.display = "block";
        
            if (!conectado) {
                inputNome.disabled = false;
                btnGerar.style.display = 'inline-block';
            }
        }
        
    }, 1000);
}


// Verificação status
function startVerificacao() {
    const footerQrCode = document.getElementById("footer-qr-code");

    const intervalId = setInterval(() => {
        if (conectado) return clearInterval(intervalId);

      $.ajax({
                url: "/dispositivo/getStatus",
        type: "GET",
        data: { sessionId: session },
        success: function (response) {
            let res = response.data; // Corrigido: acessar a chave 'data'
            
            if (res.instance && res.instance.state === 'open') {
                conectado = true;
                $('#qrcode-img').hide();
                $('#qr-generator').hide();
                $('#qr-timer').hide();
                $('#footer-qr-code').show();

                $.ajax({
                    url: "updateStatus",
                    method: "POST",
                    data: JSON.stringify({
                        id: id_device,
                        status: res.instance.state,
                        jid: res.instance.instanceName,
                        picture: null, // Sem picture na resposta atual
                        nome: inputNome.value
                    }),
                    headers: {
                        "Content-Type": "application/json",
                        "X-CSRF-TOKEN": $('meta[name="csrf-token"]').attr('content')
                    }
                });

                Swal.fire({
                    toast: true,
                    position: 'top-end',
                    icon: 'success',
                    title: "Conectado com sucesso.",
                    showConfirmButton: false,
                    timer: 5000,
                        });
                    }
                }
            });


    }, 1000);
}

// var newSession = {
//     "url": "http://localhost:3333/sessions/add",
//     "method": "POST",
//     "timeout": 0,
//     "headers": {
//         "secret": "$2a$12$VruN7Mf0FsXW2mR8WV0gTO134CQ54AmeCR.ml3wgc9guPSyKtHMgC",
//         "Content-Type": "application/json"
//     },
//     "data": JSON.stringify({
//         "sessionId": session
//     }),
// };

// $.ajax(newSession).done(function (response) {

//     qrcodeImg.src = response['qr'];
// });



// Função de verificação que será executada a cada 5 segundos
// function verificarCondicaos() {


//     var settings = {
//         "url": "http://localhost:3333/sessions/" + session + "/status",
//         "method": "GET",
//         "timeout": 0,
//         "headers": {
//             "secret": "$2a$12$VruN7Mf0FsXW2mR8WV0gTO134CQ54AmeCR.ml3wgc9guPSyKtHMgC"
//         },
//     };

//     $.ajax(settings).done(function (response) {
        
//     });
// }

// Definir o intervalo de verificação a cada 5 segundos se foi authicado


// function updateName() {
//     var name_device = $("#name_device").val();
//     var updateName = {
//         "url": "updateName",
//         "method": "POST",
//         "timeout": 0,
//         "data": JSON.stringify({
//             "name": name_device,
//             "id": id_device,

//         }),
//         "headers": {
//             "Content-Type": "application/json",
//             "X-CSRF-TOKEN": document.querySelector('meta[name="csrf-token"]').getAttribute('content')
//         }
//     };

//     $.ajax(updateName).done(function (response) {

//         const Toast = Swal.mixin({
//             toast: true,
//             position: 'top-end',
//             showConfirmButton: false,
//             timer: 5000,
//             timerProgressBar: true,
//             didOpen: (toast) => {
//                 toast.addEventListener('mouseenter', Swal.stopTimer)
//                 toast.addEventListener('mouseleave', Swal.resumeTimer)
//             }
//         })

//         Toast.fire({
//             icon: 'success',
//             title: "Nome Atualizado  com sucesso.",
//         })

//     });



// }
