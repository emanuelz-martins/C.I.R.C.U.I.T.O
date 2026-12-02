<dialog class="recorte-foto" id="recorteFotoPerfil" aria-labelledby="recorteFotoTitulo">
    <h2 id="recorteFotoTitulo">Recortar foto de perfil</h2>
    <p id="recorteFotoAjuda">Arraste o quadrado para mover e use os cantos ou o zoom para ajustar o tamanho.</p>

    <div class="recorte-foto-palco" aria-busy="true">
        <p class="recorte-foto-carregando" role="status">Abrindo foto…</p>
        <div class="recorte-foto-imagem" hidden>
            <canvas class="recorte-foto-origem" aria-hidden="true"></canvas>
            <div class="recorte-foto-area" tabindex="0" role="group" aria-label="Quadrado de recorte. Use as setas para mover."
                 aria-describedby="recorteFotoAjuda">
                <span class="recorte-foto-grade" aria-hidden="true"></span>
                <span class="recorte-foto-alca" data-canto="nw" aria-hidden="true"></span>
                <span class="recorte-foto-alca" data-canto="ne" aria-hidden="true"></span>
                <span class="recorte-foto-alca" data-canto="sw" aria-hidden="true"></span>
                <span class="recorte-foto-alca" data-canto="se" aria-hidden="true"></span>
            </div>
        </div>
    </div>
    <p class="recorte-foto-erro" role="alert" hidden></p>

    <div class="recorte-foto-controles">
        <label class="recorte-foto-zoom">
            <span>Zoom</span>
            <input type="range" min="0" max="100" value="0" disabled>
        </label>
        <div class="recorte-foto-previa">
            <canvas width="112" height="112" role="img" aria-label="Prévia do recorte"></canvas>
            <span>Prévia</span>
        </div>
    </div>
    <div class="recorte-foto-acoes">
        <button type="button" data-recorte-cancelar>Cancelar</button>
        <button type="button" data-recorte-usar disabled>Usar recorte</button>
    </div>
</dialog>
<script src="<?= htmlspecialchars($basePath . '/assets/js/recorte-foto-perfil.js?v=1', ENT_QUOTES, 'UTF-8') ?>"></script>
