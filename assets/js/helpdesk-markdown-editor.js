(function () {
    'use strict';

    // Batas ukuran harus sejalan dengan server (editor_upload.php).
    var IMAGE_MAX_BYTES = 5 * 1024 * 1024;
    var VIDEO_MAX_BYTES = 50 * 1024 * 1024;

    function csrfToken() {
        var meta = document.querySelector('meta[name="csrf-token"]');
        if (meta && meta.getAttribute('content')) return meta.getAttribute('content');
        var input = document.querySelector('input[name="csrf_token"]');
        return input ? input.value : '';
    }

    function notifyFailure(message) {
        if (window.Notiflix && window.Notiflix.Notify) {
            window.Notiflix.Notify.failure(message);
        } else if (window.console && console.warn) {
            console.warn(message);
        }
    }

    function escapeAttr(value) {
        return String(value == null ? '' : value)
            .replace(/&/g, '&amp;')
            .replace(/"/g, '&quot;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;');
    }

    function fileExtension(name) {
        var match = /\.([a-z0-9]+)$/i.exec(String(name || ''));
        return match ? match[1].toLowerCase() : '';
    }

    function isImageFile(file) {
        var type = (file && file.type || '').toLowerCase();
        if (/^image\/(jpeg|png|gif|webp)$/.test(type)) return true;
        return ['jpg', 'jpeg', 'png', 'gif', 'webp'].indexOf(fileExtension(file && file.name)) !== -1;
    }

    function isVideoFile(file) {
        var type = (file && file.type || '').toLowerCase();
        if (type === 'video/mp4') return true;
        return fileExtension(file && file.name) === 'mp4';
    }

    // Upload gambar/video ke endpoint server yang sudah ada. Callback menerima
    // (url, type, namaFile) dengan type "image" atau "video".
    function uploadMedia(blob, callback) {
        var data = new FormData();
        var name = (blob && blob.name) ? blob.name : 'file';
        data.append('upload', blob, name);

        var token = csrfToken();
        if (token) data.append('csrf_token', token);

        var headers = { 'Accept': 'application/json' };
        if (token) headers['X-CSRF-Token'] = token;

        var endpoint = window.HELPDESK_EDITOR_UPLOAD_URL || 'editor_upload.php';

        return fetch(endpoint, {
            method: 'POST',
            body: data,
            credentials: 'same-origin',
            headers: headers
        }).then(function (response) {
            return response.json().catch(function () { return {}; }).then(function (json) {
                if (!response.ok || !json.url) {
                    var msg = (json && json.error && json.error.message)
                        ? json.error.message
                        : 'Gagal mengunggah file.';
                    throw new Error(msg);
                }
                callback(json.url, json.type || 'image', name);
            });
        });
    }

    // Hook addImageBlobHook milik Toast UI (paste/toolbar gambar).
    function uploadImageBlob(blob, callback) {
        uploadMedia(blob, function (url, type, name) {
            if (type !== 'image') {
                notifyFailure('File bukan gambar yang didukung.');
                return;
            }
            callback(url, name || 'gambar');
        }).catch(function (error) {
            notifyFailure(error && error.message ? error.message : 'Gagal mengunggah gambar.');
        });
    }

    var DEFAULT_TOOLBAR = [
        ['heading', 'bold', 'italic', 'strike'],
        ['hr', 'quote'],
        ['ul', 'ol', 'indent', 'outdent'],
        ['table', 'image', 'link'],
        ['code', 'codeblock']
    ];

    // Tag <video> dipertahankan sebagai HTML block di WYSIWYG. Tanpa renderer
    // ini Toast UI membuang tag video saat konversi HTML <-> Markdown.
    function videoHtmlRenderer(node) {
        var attrs = (node && (node.attributes || node.attrs)) || {};
        var children = (node && node.childrenHTML) || '';
        return [
            { type: 'openTag', tagName: 'video', outerNewLine: true, attributes: attrs },
            { type: 'html', content: children },
            { type: 'closeTag', tagName: 'video', outerNewLine: true }
        ];
    }

    // Serialisasi video ke markdown sebagai blok multi-baris:
    //   <video ...>
    //   </video>
    // Tag pembuka harus berdiri sendiri di satu baris agar dikenali sebagai
    // HTML block oleh parser markdown Toast UI.
    function videoMarkdownRenderer(info) {
        var node = info && info.node;
        if (!node || !node.type) return {};

        var tag = node.type.name;
        var attrs = (node.attrs && node.attrs.htmlAttrs) || {};
        var open = '<' + tag;

        Object.keys(attrs).forEach(function (name) {
            // class="html-block" hanya artefak editor, jangan disimpan.
            if (name === 'class') return;
            var value = attrs[name] == null ? '' : String(attrs[name]).replace(/"/g, "'");
            open += value === '' ? ' ' + name : ' ' + name + '="' + value + '"';
        });

        if (tag === 'video' && !/\bcontrols\b/i.test(open)) {
            open += ' controls';
        }
        open += '>';

        if (tag === 'video') {
            return { text: open + '\n</' + tag + '>' };
        }

        var children = (node.attrs && node.attrs.childrenHTML) || '';
        return { text: open + children + '</' + tag + '>' };
    }

    // Sisipkan video ke editor pada posisi kursor. Untuk WYSIWYG, pindah ke
    // mode markdown sebentar agar HTML mentah bisa masuk, lalu kembali.
    function insertVideo(editor, url) {
        var html = '<video controls="controls" src="' + escapeAttr(url) + '">\n</video>';
        var wasWysiwyg = false;
        try { wasWysiwyg = editor.isWysiwygMode(); } catch (e) { wasWysiwyg = false; }

        if (wasWysiwyg) editor.changeMode('markdown');
        editor.replaceSelection('\n\n' + html + '\n\n');
        if (wasWysiwyg) editor.changeMode('wysiwyg');
        editor.focus();
    }

    function insertImage(editor, url, name) {
        editor.exec('addImage', { imageUrl: url, altText: name || 'gambar' });
        editor.focus();
    }

    function handleDroppedFile(editor, file) {
        if (isImageFile(file)) {
            if (file.size > IMAGE_MAX_BYTES) {
                notifyFailure('Ukuran gambar maksimal 5MB.');
                return Promise.resolve();
            }
            return uploadMedia(file, function (url, type, name) {
                if (type !== 'image') {
                    notifyFailure('File bukan gambar yang didukung.');
                    return;
                }
                insertImage(editor, url, name);
            }).catch(function (error) {
                notifyFailure(error && error.message ? error.message : 'Gagal mengunggah gambar.');
            });
        }

        if (isVideoFile(file)) {
            if (file.size > VIDEO_MAX_BYTES) {
                notifyFailure('Ukuran video maksimal 50MB.');
                return Promise.resolve();
            }
            return uploadMedia(file, function (url, type) {
                if (type !== 'video') {
                    notifyFailure('File bukan video MP4 yang valid.');
                    return;
                }
                try {
                    insertVideo(editor, url);
                } catch (e) {
                    notifyFailure('Gagal menyisipkan video ke editor.');
                }
            }).catch(function (error) {
                notifyFailure(error && error.message ? error.message : 'Gagal mengunggah video.');
            });
        }

        notifyFailure('Format file tidak didukung. Gunakan gambar JPG/PNG/GIF/WEBP atau video MP4.');
        return Promise.resolve();
    }

    function handleDroppedFiles(editor, files) {
        var queue = Promise.resolve();
        Array.prototype.forEach.call(files, function (file) {
            queue = queue.then(function () { return handleDroppedFile(editor, file); });
        });
        queue.catch(function () { /* sudah diberitahu lewat notifyFailure */ });
    }

    function hasFilePayload(event) {
        var dt = event.dataTransfer;
        if (!dt) return false;
        if (dt.types) {
            for (var i = 0; i < dt.types.length; i++) {
                if (dt.types[i] === 'Files') return true;
            }
        }
        return !!(dt.files && dt.files.length);
    }

    // Drag & drop foto/video pada area editor. Handler dipasang di fase
    // capture agar menang atas handler drop bawaan Toast UI (khusus gambar).
    function setupDropZone(host, editor) {
        function clearDragState() {
            host.classList.remove('is-dragover');
        }

        host.addEventListener('dragenter', function (event) {
            if (!hasFilePayload(event)) return;
            event.preventDefault();
            event.stopPropagation();
            host.classList.add('is-dragover');
        }, true);

        host.addEventListener('dragover', function (event) {
            if (!hasFilePayload(event)) return;
            event.preventDefault();
            event.stopPropagation();
            if (event.dataTransfer) event.dataTransfer.dropEffect = 'copy';
            host.classList.add('is-dragover');
        }, true);

        host.addEventListener('dragleave', function (event) {
            // Hapus highlight hanya saat kursor benar-benar keluar dari editor.
            if (!event.relatedTarget || !host.contains(event.relatedTarget)) {
                clearDragState();
            }
        }, true);

        host.addEventListener('drop', function (event) {
            if (!hasFilePayload(event)) return;
            event.preventDefault();
            event.stopPropagation();
            clearDragState();

            var files = event.dataTransfer && event.dataTransfer.files;
            if (!files || !files.length) return;
            handleDroppedFiles(editor, files);
        }, true);
    }

    // Pengganti createHelpdeskEditor CKEditor. Tetap mengembalikan Promise agar
    // pemanggilan di halaman lama tidak perlu berubah banyak.
    window.createHelpdeskEditor = function (element, options) {
        return new Promise(function (resolve, reject) {
            if (!element) {
                reject(new Error('Elemen editor tidak ditemukan.'));
                return;
            }
            if (!window.toastui || !window.toastui.Editor) {
                reject(new Error('Toast UI Editor tidak tersedia.'));
                return;
            }

            var opts = options || {};
            var rows = parseInt(element.getAttribute('rows') || '8', 10);
            if (!rows || rows < 4) rows = 8;
            var height = opts.height || (Math.max(260, rows * 32) + 'px');
            var allowMedia = opts.allowImage !== false;
            var toolbarItems = opts.toolbarItems || DEFAULT_TOOLBAR;
            if (!allowMedia) {
                // Halaman publik tidak boleh menawarkan upload media; hook upload
                // juga dimatikan agar paste/drop gambar tidak memanggil endpoint login.
                toolbarItems = toolbarItems.map(function (group) {
                    return group.filter(function (item) { return item !== 'image'; });
                }).filter(function (group) { return group.length > 0; });
            }

            var host = document.createElement('div');
            host.className = 'helpdesk-md-editor';
            element.parentNode.insertBefore(host, element.nextSibling);

            var editor = null;
            try {
                editor = new window.toastui.Editor({
                    el: host,
                    height: height,
                    initialEditType: opts.initialEditType || 'wysiwyg',
                    previewStyle: (window.innerWidth < 768) ? 'tab' : 'vertical',
                    initialValue: '',
                    placeholder: element.getAttribute('placeholder') || '',
                    usageStatistics: false,
                    hideModeSwitch: false,
                    toolbarItems: toolbarItems,
                    customHTMLRenderer: {
                        htmlBlock: { video: videoHtmlRenderer }
                    },
                    customMarkdownRenderer: {
                        html: videoMarkdownRenderer
                    },
                    hooks: allowMedia ? {
                        addImageBlobHook: uploadImageBlob
                    } : {}
                });

                // Data lama tersimpan sebagai HTML. setHTML juga mengonversinya
                // ke markdown bila pengguna beralih ke mode Markdown.
                if (element.value && element.value.trim() !== '') {
                    editor.setHTML(element.value);
                }
                element.classList.add('d-none');

                if (allowMedia) {
                    setupDropZone(host, editor);
                }
            } catch (error) {
                if (editor) {
                    try { editor.destroy(); } catch (e) { /* abaikan */ }
                }
                if (host.parentNode) host.parentNode.removeChild(host);
                reject(error);
                return;
            }

            // Toast UI tidak menulis otomatis ke textarea. Sync di fase capture
            // supaya nilai sudah benar sebelum handler submit halaman berjalan.
            var form = element.closest ? element.closest('form') : null;
            if (form) {
                form.addEventListener('submit', function () {
                    try { element.value = editor.getHTML(); } catch (e) { /* abaikan */ }
                }, true);
            }

            resolve({
                getData: function () { return editor.getHTML(); },
                getHTML: function () { return editor.getHTML(); },
                getMarkdown: function () { return editor.getMarkdown(); },
                insertText: function (text) {
                    editor.insertText(text);
                    editor.focus();
                },
                replaceSelection: function (text) {
                    editor.replaceSelection(text);
                    editor.focus();
                },
                focus: function () { editor.focus(); },
                destroy: function () {
                    try { editor.destroy(); } catch (e) { /* abaikan */ }
                    if (host.parentNode) host.parentNode.removeChild(host);
                    element.classList.remove('d-none');
                },
                raw: editor
            });
        });
    };
})();
