<!DOCTYPE html>
<html lang="pt-br">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Scanner Celular Remoto</title>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <script src="https://unpkg.com/html5-qrcode" type="text/javascript"></script>
    <style>
        body { 
            font-family: 'Segoe UI', sans-serif; 
            background-color: #f0f2f5; 
            display: flex; 
            flex-direction: column; 
            align-items: center; 
            padding: 20px; 
            margin: 0;
        }
        .box { 
            background: white; 
            color: #333; 
            padding: 20px; 
            border-radius: 10px; 
            width: 100%; 
            max-width: 500px; 
            text-align: center; 
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
        }
        #reader { 
            width: 100%; 
            border-radius: 8px; 
            overflow: hidden; 
            border: 2px solid #28a745; 
            display: none; 
            margin-bottom: 20px;
        }
        .btn-scan { 
            width: 100%; 
            padding: 15px; 
            background: #28a745; 
            color: white; 
            border: none; 
            border-radius: 5px; 
            font-size: 1.2em; 
            cursor: pointer; 
            font-weight: bold; 
            margin-bottom: 15px; 
        }
        #status { 
            margin-top: 15px; 
            font-weight: bold; 
            padding: 15px; 
            border-radius: 5px; 
            display: none; 
            font-size: 1.1em;
        }
        p { color: #666; line-height: 1.5; }
    </style>
</head>
<body>
    <div class="box">
        <h2 style="margin-top:0; color:#333;"><i class="fas fa-mobile-alt"></i> Controle Remoto</h2>
        <p>Aponte a câmera do celular para o código de barras do produto. Ele será enviado <b>automaticamente</b> para a tela de Gestão aberta no seu computador.</p>
        
        <div style="background: #e9ecef; padding: 15px; border-radius: 8px; margin-bottom: 20px; text-align: left;">
            <label style="font-weight:bold; color:#333; display:block; margin-bottom: 5px;">O que este código deve fazer no PC?</label>
            <select id="modoLeitor" style="width: 100%; padding: 10px; border-radius: 5px; border: 1px solid #ccc; font-size:16px;">
                <option value="buscar">🔍 Buscar Produto (Padrão)</option>
                <option value="inserir">➕ Preencher Código de Barras (Salvar no Produto Atual)</option>
            </select>
        </div>

        <!-- Insecure Context Warning -->
        <div id="avisoSeguranca" style="display: none; background: #fff3cd; color: #856404; border: 1px solid #ffeeba; padding: 15px; border-radius: 8px; text-align: left; margin-bottom: 15px; font-size: 0.9em; line-height: 1.4;">
            <strong style="color: #664d03; font-size: 1.05em; display: block; margin-bottom: 5px;"><i class="fas fa-exclamation-triangle"></i> Conexão HTTP Sem Criptografia</strong>
            O navegador bloqueia a câmera ao vivo em sites sem HTTPS (conexão segura).
            <div style="margin-top: 10px;">
                <b>Você pode:</b>
                <ul style="margin: 5px 0; padding-left: 15px; list-style-type: disc;">
                    <li>Usar o botão <b>Tirar Foto (Sem HTTPS)</b> abaixo. Ele abrirá a câmera padrão do seu celular para tirar uma foto do código.</li>
                    <li>Liberar temporariamente no Chrome do celular acessando <code style="background: #f8f9fa; padding: 2px 4px; border-radius: 3px; font-size: 0.9em; word-break: break-all;">chrome://flags</code>, buscando por <i>"unsafely-treat-insecure-origin-as-secure"</i>, ativando-a e adicionando o endereço <code id="lblIPServidor" style="background: #f8f9fa; padding: 2px 4px; border-radius: 3px; font-size: 0.9em; font-weight: bold;"></code> e reiniciando o Chrome.</li>
                </ul>
            </div>
        </div>

        <button class="btn-scan" id="btnStartScan" onclick="iniciarScanner()"><i class="fas fa-video"></i> Câmera ao Vivo</button>
        
        <!-- Native Camera Fallback Button (visible/prominent on HTTP) -->
        <button class="btn-scan" id="btnFallbackScan" style="background: #e67e22; display: none;" onclick="document.getElementById('fileFallback').click()"><i class="fas fa-camera-retro"></i> Tirar Foto (Sem HTTPS)</button>
        <input type="file" id="fileFallback" accept="image/*" capture="environment" style="display: none;" onchange="processarFoto(this)">

        <button class="btn-scan" id="btnStopScan" style="display:none; background:#dc3545;" onclick="pararScanner()"><i class="fas fa-stop"></i> Parar</button>
        
        <div id="reader"></div>
        <div id="status"></div>

        <div style="margin-top: 20px; border-top: 1px solid #eee; padding-top: 20px;">
            <p>Se a câmera não abrir, digite o código:</p>
            <input type="text" id="codigoManual" placeholder="Código de barras..." style="width: 100%; padding: 12px; font-size: 1.1em; box-sizing: border-box; border: 2px solid #ccc; border-radius: 5px; margin-bottom: 10px;">
            <button class="btn-scan" style="background:#007bff; margin-bottom:0;" onclick="enviarManual()"><i class="fas fa-paper-plane"></i> Enviar</button>
        </div>
    </div>

    <audio id="beepSound" src="https://www.soundjay.com/buttons/sounds/beep-07a.mp3" preload="auto"></audio>

    <script>
        let html5QrcodeScanner = null;

        function mostrarStatus(msg, cor) {
            const el = document.getElementById('status');
            el.innerHTML = msg;
            el.style.backgroundColor = cor;
            el.style.color = 'white';
            el.style.display = 'block';
            setTimeout(() => { el.style.display = 'none'; }, 5000);
        }

        // Detecta conexão HTTP insegura e exibe alertas explicativos
        window.addEventListener('load', () => {
            const isLocal = ['localhost', '127.0.0.1'].includes(window.location.hostname);
            const isSecure = window.isSecureContext || window.location.protocol === 'https:';
            
            if (!isSecure && !isLocal) {
                document.getElementById('avisoSeguranca').style.display = 'block';
                document.getElementById('btnFallbackScan').style.display = 'block';
                document.getElementById('btnStartScan').style.backgroundColor = '#6c757d'; // cor neutra para sinalizar fallback
                
                const cleanUrl = window.location.origin;
                document.getElementById('lblIPServidor').innerText = cleanUrl;
            }
        });

        function iniciarScanner() {
            document.getElementById('reader').style.display = 'block';
            document.getElementById('btnStartScan').style.display = 'none';
            document.getElementById('btnFallbackScan').style.display = 'none';
            document.getElementById('btnStopScan').style.display = 'block';
            
            html5QrcodeScanner = new Html5Qrcode("reader");
            html5QrcodeScanner.start(
                { facingMode: "environment" }, { fps: 10, qrbox: { width: 250, height: 150 } },
                (decodedText) => {
                    document.getElementById('beepSound').play();
                    
                    // Pausa temporariamente para não ler o mesmo código seguidas vezes muito rápido
                    html5QrcodeScanner.pause();
                    
                    enviarParaPC(decodedText);
                    
                    // Retoma a leitura após 2 segundos
                    setTimeout(() => {
                        const state = html5QrcodeScanner.getState();
                        const isPaused = (typeof Html5QrcodeScannerState !== 'undefined')
                            ? (state === Html5QrcodeScannerState.PAUSED)
                            : (state === 3 || state === 'PAUSED');
                            
                        if (isPaused) {
                            html5QrcodeScanner.resume();
                        }
                    }, 2000);
                }, 
                (error) => { }
            ).catch(err => {
                alert("Erro ao abrir a câmera: " + err + "\n\nSeu celular pode ter bloqueado por falta de conexão HTTPS. Tente usar o botão 'Tirar Foto' ou configure o Chrome.");
                pararScanner();
            });
        }

        function pararScanner() {
            if(html5QrcodeScanner) {
                html5QrcodeScanner.stop().then(() => {
                    document.getElementById('reader').style.display = 'none';
                    document.getElementById('btnStartScan').style.display = 'block';
                    
                    // Se for insecure, mostra o fallback novamente
                    const isLocal = ['localhost', '127.0.0.1'].includes(window.location.hostname);
                    const isSecure = window.isSecureContext || window.location.protocol === 'https:';
                    if (!isSecure && !isLocal) {
                        document.getElementById('btnFallbackScan').style.display = 'block';
                    }
                    
                    document.getElementById('btnStopScan').style.display = 'none';
                }).catch(err => {});
            }
        }

        // Processa foto tirada pela câmera nativa do celular (fallback offline/HTTP)
        function processarFoto(input) {
            if (!input.files || input.files.length === 0) return;
            const file = input.files[0];
            
            document.getElementById('reader').style.display = 'block';
            mostrarStatus("<i class='fas fa-spinner fa-spin'></i> Lendo imagem...", "#f39c12");
            
            if (!html5QrcodeScanner) {
                html5QrcodeScanner = new Html5Qrcode("reader");
            }
            
            html5QrcodeScanner.scanFile(file, true)
                .then(decodedText => {
                    document.getElementById('beepSound').play();
                    mostrarStatus("✅ Código lido com sucesso!", "#28a745");
                    enviarParaPC(decodedText);
                })
                .catch(err => {
                    console.error(err);
                    mostrarStatus("❌ Não foi possível ler o código. Aproxime mais e tire a foto focada no código de barras.", "#dc3545");
                });
        }

        function enviarManual() {
            const codigo = document.getElementById('codigoManual').value.trim();
            if(!codigo) {
                mostrarStatus("Digite um código primeiro!", "#f39c12");
                return;
            }
            document.getElementById('codigoManual').value = '';
            enviarParaPC(codigo);
        }

        function enviarParaPC(codigo) {
            mostrarStatus("<i class='fas fa-spinner fa-spin'></i> Enviando " + codigo + "...", "#f39c12");
            const modo = document.getElementById('modoLeitor').value;
            
            const fd = new FormData();
            fd.append('codigo', codigo);
            fd.append('modo', modo);

            fetch('gestao_estoque.php?ajax=1&acao=gravar_scan_remoto', { method: 'POST', body: fd })
                .then(res => res.json())
                .then(data => {
                    if (data.status === 'sucesso') {
                        mostrarStatus("✅ " + codigo + " enviado p/ o PC!", "#28a745");
                    } else {
                        mostrarStatus("❌ Erro ao enviar código", "#dc3545");
                    }
                })
                .catch(e => {
                    mostrarStatus("❌ Erro de conexão com o servidor", "#dc3545");
                });
        }
    </script>
</body>
</html>
