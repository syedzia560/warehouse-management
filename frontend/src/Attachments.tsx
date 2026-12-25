import { useEffect, useRef, useState } from "react";
import {
  Download,
  ExternalLink,
  FileText,
  Paperclip,
  Trash2,
  Upload,
  X,
} from "lucide-react";
import { api, date, type Row } from "./api";
import { Button, Modal } from "./ui";

export const ALLOWED_EXTENSIONS = [
  "pdf",
  "jpg",
  "jpeg",
  "png",
  "webp",
  "xlsx",
  "csv",
  "doc",
  "docx",
];
export const ACCEPT_ATTR = ALLOWED_EXTENSIONS.map((e) => "." + e).join(",");
export const MAX_FILES = 10;
export const MAX_FILE_BYTES = 10 * 1024 * 1024;

export const formatBytes = (bytes: number): string => {
  if (!Number.isFinite(bytes) || bytes <= 0) return "0 B";
  if (bytes < 1024) return `${bytes} B`;
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
  return `${(bytes / (1024 * 1024)).toFixed(2)} MB`;
};

export async function uploadRecordFiles(
  relatedType: string,
  relatedId: number,
  files: File[],
  notes?: string,
): Promise<Row[]> {
  if (!files.length) return [];
  const form = new FormData();
  form.append("related_type", relatedType);
  form.append("related_id", String(relatedId));
  if (notes?.trim()) form.append("notes", notes.trim());
  for (const file of files) {
    form.append("files[]", file);
  }
  const res = await api<{ data: Row[] }>("/files", "POST", form);
  return res.data ?? [];
}

/**
 * Helper to upload optional files after a record save without hiding a successful save.
 */
export async function attachAfterSave(
  relatedType: string,
  relatedId: number | undefined | null,
  files: File[],
  notes?: string,
): Promise<string | null> {
  if (!files.length || !relatedId) return null;
  try {
    await uploadRecordFiles(relatedType, Number(relatedId), files, notes);
    return null;
  } catch (err) {
    return `Record saved, but document upload failed: ${(err as Error).message} You can retry from the Files button.`;
  }
}

export function DocumentUploadField({
  files,
  onChange,
  label = "Supporting documents (optional)",
  notes,
  onNotesChange,
  disabled = false,
}: {
  files: File[];
  onChange: (next: File[]) => void;
  label?: string;
  notes?: string;
  onNotesChange?: (v: string) => void;
  disabled?: boolean;
}) {
  const inputRef = useRef<HTMLInputElement>(null);
  const [dragActive, setDragActive] = useState(false);
  const [localError, setLocalError] = useState("");

  const addFiles = (incoming: FileList | File[]) => {
    setLocalError("");
    const next = [...files];
    const errors: string[] = [];

    for (const file of Array.from(incoming)) {
      if (next.length >= MAX_FILES) {
        errors.push(`Maximum ${MAX_FILES} files per upload.`);
        break;
      }
      const ext = file.name.split(".").pop()?.toLowerCase() ?? "";
      if (!ALLOWED_EXTENSIONS.includes(ext)) {
        errors.push(`${file.name}: unsupported file type (.${ext || "unknown"}).`);
        continue;
      }
      if (file.size <= 0 || file.size > MAX_FILE_BYTES) {
        errors.push(`${file.name}: must be between 1 B and 10 MB.`);
        continue;
      }
      const dup = next.some(
        (existing) =>
          existing.name === file.name &&
          existing.size === file.size &&
          existing.lastModified === file.lastModified,
      );
      if (!dup) next.push(file);
    }

    if (errors.length) setLocalError(errors.join(" "));
    onChange(next);
  };

  return (
    <div className="upload-field">
      <div className="upload-field-head">
        <span>{label}</span>
        <small>
          PDF, images, Excel, CSV, or Word · up to {MAX_FILES} files (10 MB each)
        </small>
      </div>
      <div
        className={"upload-dropzone" + (dragActive ? " drag-active" : "")}
        onDragOver={(e) => {
          e.preventDefault();
          if (!disabled) setDragActive(true);
        }}
        onDragLeave={() => setDragActive(false)}
        onDrop={(e) => {
          e.preventDefault();
          setDragActive(false);
          if (!disabled && e.dataTransfer.files.length) {
            addFiles(e.dataTransfer.files);
          }
        }}
      >
        <input
          ref={inputRef}
          type="file"
          multiple
          accept={ACCEPT_ATTR}
          disabled={disabled}
          aria-label={label}
          className="upload-hidden-input"
          onChange={(e) => {
            if (e.target.files?.length) addFiles(e.target.files);
            e.target.value = "";
          }}
        />
        <Upload size={16} aria-hidden="true" />
        <div className="upload-dropzone-text">
          <strong>Drop receipts, photos, or documents here</strong>
          <span>
            or{" "}
            <button
              type="button"
              className="table-link"
              disabled={disabled}
              onClick={() => inputRef.current?.click()}
            >
              browse files
            </button>
          </span>
        </div>
      </div>
      {files.length > 0 && (
        <ul className="upload-file-list" aria-label="Selected files">
          {files.map((file, idx) => (
            <li className="upload-file-chip" key={`${file.name}-${file.size}-${idx}`}>
              <FileText size={14} aria-hidden="true" />
              <span className="upload-file-name" title={file.name}>
                {file.name}
              </span>
              <small>{formatBytes(file.size)}</small>
              <button
                type="button"
                className="icon-btn"
                aria-label={`Remove ${file.name}`}
                disabled={disabled}
                onClick={() => onChange(files.filter((_, i) => i !== idx))}
              >
                <X size={13} />
              </button>
            </li>
          ))}
        </ul>
      )}
      {onNotesChange !== undefined && files.length > 0 && (
        <input
          type="text"
          className="upload-note-input"
          aria-label="Document note"
          placeholder="Optional document label (e.g. Gate pass, Fuel bill)"
          maxLength={255}
          value={notes ?? ""}
          disabled={disabled}
          onChange={(e) => onNotesChange(e.target.value)}
        />
      )}
      {localError && (
        <p className="error" role="alert">
          {localError}
        </p>
      )}
    </div>
  );
}

export function FilesButton({
  count = 0,
  onClick,
  label = "Files",
}: {
  count?: number;
  onClick: () => void;
  label?: string;
}) {
  return (
    <Button secondary onClick={onClick}>
      <Paperclip size={13} aria-hidden="true" />{" "}
      {count > 0 ? `${label} (${count})` : label}
    </Button>
  );
}

export function AttachmentsModal({
  relatedType,
  relatedId,
  title,
  canWrite,
  onClose,
  onChanged,
}: {
  relatedType: string;
  relatedId: number;
  title: string;
  canWrite: boolean;
  onClose: () => void;
  onChanged?: () => void;
}) {
  const [rows, setRows] = useState<Row[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [queued, setQueued] = useState<File[]>([]);
  const [notes, setNotes] = useState("");
  const [busy, setBusy] = useState(false);

  const load = () => {
    setLoading(true);
    setError("");
    api<{ data: Row[] }>(
      `/files?related_type=${encodeURIComponent(relatedType)}&related_id=${relatedId}`,
    )
      .then((res) => setRows(res.data ?? []))
      .catch((e) => setError((e as Error).message))
      .finally(() => setLoading(false));
  };

  useEffect(() => {
    load();
  }, [relatedType, relatedId]);

  const handleUpload = async () => {
    if (!queued.length) return;
    setBusy(true);
    setError("");
    try {
      await uploadRecordFiles(relatedType, relatedId, queued, notes);
      setQueued([]);
      setNotes("");
      load();
      onChanged?.();
    } catch (e) {
      setError((e as Error).message);
    } finally {
      setBusy(false);
    }
  };

  const handleDelete = async (file: Row) => {
    if (
      !window.confirm(
        `Permanently delete "${file.original_name}" from Google Drive? This cannot be undone.`,
      )
    ) {
      return;
    }
    setBusy(true);
    setError("");
    try {
      await api(`/files/${file.id}`, "DELETE");
      load();
      onChanged?.();
    } catch (e) {
      setError((e as Error).message);
    } finally {
      setBusy(false);
    }
  };

  const isPreviewable = (mime: string) =>
    mime === "application/pdf" || mime.startsWith("image/");

  return (
    <Modal title={`${title} · documents`} wide onClose={onClose}>
      <div className="modal-body">
        <p className="modal-subtitle">
          Uploaded documents are stored privately on Google Drive and linked to
          this record.
        </p>
        {error && (
          <p className="error" role="alert">
            {error}
          </p>
        )}
        {canWrite && (
          <div className="attachments-upload-box">
            <DocumentUploadField
              files={queued}
              onChange={setQueued}
              label="Add documents"
              notes={notes}
              onNotesChange={setNotes}
              disabled={busy}
            />
            {queued.length > 0 && (
              <div className="attachments-upload-actions">
                <Button disabled={busy} onClick={handleUpload}>
                  <Upload size={14} />{" "}
                  {busy
                    ? "Uploading…"
                    : `Upload ${queued.length} ${queued.length === 1 ? "file" : "files"}`}
                </Button>
              </div>
            )}
          </div>
        )}
        {loading ? (
          <p className="simple-loading">Loading documents…</p>
        ) : rows.length > 0 ? (
          <div className="table-scroll">
            <table>
              <thead>
                <tr>
                  <th>File</th>
                  <th>Size</th>
                  <th>Uploaded</th>
                  <th />
                </tr>
              </thead>
              <tbody>
                {rows.map((file) => (
                  <tr key={file.id}>
                    <td>
                      <strong>{file.original_name}</strong>
                      <small className="row-detail">
                        {file.notes ? `${file.notes} · ` : ""}
                        {file.disk === "google_drive"
                          ? "Google Drive"
                          : "Local storage"}
                        {file.uploaded_by_name
                          ? ` · ${file.uploaded_by_name}`
                          : ""}
                      </small>
                    </td>
                    <td className="numeric">{formatBytes(file.size_bytes)}</td>
                    <td>{date(file.created_at)}</td>
                    <td>
                      <div className="row-actions">
                        {isPreviewable(String(file.mime_type ?? "")) && (
                          <a
                            className="export-link"
                            href={file.preview_url}
                            target="_blank"
                            rel="noopener noreferrer"
                          >
                            <ExternalLink size={13} /> View
                          </a>
                        )}
                        <a className="export-link" href={file.download_url}>
                          <Download size={13} /> Download
                        </a>
                        {canWrite && (
                          <Button
                            secondary
                            disabled={busy}
                            onClick={() => handleDelete(file)}
                          >
                            <span className="danger-text">
                              <Trash2 size={13} /> Delete
                            </span>
                          </Button>
                        )}
                      </div>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        ) : (
          <p className="simple-loading">No documents attached yet.</p>
        )}
      </div>
      <footer>
        <Button secondary onClick={onClose}>
          Close
        </Button>
      </footer>
    </Modal>
  );
}
