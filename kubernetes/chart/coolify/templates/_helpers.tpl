{{- define "coolify.name" -}}
{{- if contains "coolify" .Release.Name }}{{ .Release.Name | trunc 40 | trimSuffix "-" }}{{ else }}{{ printf "%s-coolify" .Release.Name | trunc 40 | trimSuffix "-" }}{{ end -}}
{{- end }}

{{- define "coolify.selector" -}}
app.kubernetes.io/name: coolify
app.kubernetes.io/instance: {{ .root.Release.Name }}
app.kubernetes.io/component: {{ .component }}
{{- end }}

{{- define "coolify.labels" -}}
{{ include "coolify.selector" . }}
app.kubernetes.io/version: {{ .root.Chart.AppVersion | quote }}
app.kubernetes.io/managed-by: {{ .root.Release.Service }}
app.kubernetes.io/part-of: coolify
helm.sh/chart: {{ printf "%s-%s" .root.Chart.Name .root.Chart.Version | replace "+" "_" }}
{{- end }}

{{- define "coolify.image" -}}
{{- if .Values.image.digest }}{{ .Values.image.repository }}@{{ .Values.image.digest }}{{ else }}{{ .Values.image.repository }}:{{ .Values.image.tag | default .Chart.AppVersion }}{{ end -}}
{{- end }}

{{- define "coolify.secretName" -}}
{{ .Values.existingSecret | default (printf "%s-secrets" (include "coolify.name" .)) }}
{{- end }}

{{- define "coolify.claimName" -}}
{{ .Values.storage.existingClaim | default (printf "%s-storage" (include "coolify.name" .)) }}
{{- end }}

{{- define "coolify.podSettings" -}}
serviceAccountName: {{ .serviceAccount | default (include "coolify.name" .root) }}
automountServiceAccountToken: {{ if .serviceAccount }}true{{ else }}false{{ end }}
enableServiceLinks: false
securityContext:
  runAsNonRoot: true
  runAsUser: 9999
  runAsGroup: 9999
  fsGroup: 9999
  fsGroupChangePolicy: OnRootMismatch
  seccompProfile: {type: RuntimeDefault}
{{- include "coolify.placement" .root }}
{{- end }}

{{- define "coolify.placement" -}}
{{- with .Values.imagePullSecrets }}
imagePullSecrets: {{- toYaml . | nindent 2 }}
{{- end }}
{{- with .Values.nodeSelector }}
nodeSelector: {{- toYaml . | nindent 2 }}
{{- end }}
{{- with .Values.tolerations }}
tolerations: {{- toYaml . | nindent 2 }}
{{- end }}
{{- with .Values.affinity }}
affinity: {{- toYaml . | nindent 2 }}
{{- end }}
{{- end }}

{{- define "coolify.containerSecurity" -}}
allowPrivilegeEscalation: false
capabilities: {drop: [ALL]}
{{- end }}

{{/* Runs the program .run as a child of a shell. The image stops with SIGQUIT and a first process ignores
     signals that it does not handle, so without this most programs run until Kubernetes kills them. */}}
{{- define "coolify.run" -}}
command:
  - sh
  - -c
  - |
    trap 'kill -TERM "$child" 2>/dev/null' TERM QUIT
    "$@" &
    child=$!
    while :; do
      wait "$child"
      code=$?
      kill -0 "$child" 2>/dev/null || exit "$code"
    done
  - coolify
  {{- range .run }}
  - {{ . | quote }}
  {{- end }}
{{- end }}

{{/* A container of the Coolify image: role, command and resources differ, the rest is the same. */}}
{{- define "coolify.container" -}}
image: {{ include "coolify.image" .root | quote }}
imagePullPolicy: {{ .root.Values.image.pullPolicy }}
securityContext: {{- include "coolify.containerSecurity" .root | nindent 2 }}
envFrom:
  - configMapRef: {name: {{ include "coolify.name" .root }}-config}
  - secretRef: {name: {{ include "coolify.secretName" .root }}}
{{- with .root.Values.envFrom }}
{{ toYaml . | indent 2 }}
{{- end }}
env:
  - {name: COOLIFY_POD_ROLE, value: {{ .role }}}
{{- if eq .role "migration" }}
  - name: KUBERNETES_MIGRATION_RUN
    valueFrom: {fieldRef: {fieldPath: "metadata.labels['batch.kubernetes.io/controller-uid']"}}
{{- end }}
{{- if .root.Values.rootUser.existingSecret }}
  - {name: ROOT_USER_REQUIRED, value: "true"}
{{- if eq .role "migration" }}
{{- range $variable, $key := dict "ROOT_USERNAME" "username" "ROOT_USER_EMAIL" "email" "ROOT_USER_PASSWORD" "password" }}
  - name: {{ $variable }}
    valueFrom: {secretKeyRef: {name: {{ $.root.Values.rootUser.existingSecret }}, key: {{ $key }}, optional: true}}
{{- end }}
{{- end }}
{{- end }}
volumeMounts:
  - {name: storage, mountPath: /var/www/html/storage/app, subPath: app}
  - {name: storage, mountPath: /data/coolify/flux, subPath: flux}
  # SSH connections are shared through sockets, which only work inside one pod.
  - {name: mux, mountPath: /var/www/html/storage/app/ssh/mux}
{{- if .root.Values.extraCa.configMap }}
  - {name: ca, mountPath: /etc/ssl/certs/ca-certificates.crt, subPath: ca-certificates.crt, readOnly: true}
{{- end }}
{{- end }}

{{- define "coolify.volumes" -}}
- name: storage
  persistentVolumeClaim: {claimName: {{ include "coolify.claimName" .root }}}
- name: mux
  emptyDir: {medium: Memory, sizeLimit: 16Mi}
{{- if .root.Values.extraCa.configMap }}
- name: ca
  emptyDir: {}
- name: extra-ca
  configMap: {name: {{ .root.Values.extraCa.configMap }}}
{{- end }}
{{- end }}

{{/*
Every pod starts with this. The volume hides the directories of the image, so create what is missing. It must be
before any mount inside a directory of the volume, because the kubelet creates a missing directory for root.
*/}}
{{- define "coolify.prepare" -}}
- name: prepare-storage
  image: {{ include "coolify.image" . | quote }}
  imagePullPolicy: {{ .Values.image.pullPolicy }}
  securityContext: {{- include "coolify.containerSecurity" . | nindent 4 }}
  command: [sh, -c]
  args:
    - |
      set -e
      for directory in ssh/keys ssh/mux applications databases services backups images deployments upload public; do
        mkdir -p "/volume/app/$directory"
      done
      mkdir -p /volume/flux
      chmod 700 /volume/app/ssh /volume/app/ssh/keys /volume/flux
  resources:
    requests: {cpu: 10m, memory: 16Mi}
    limits: {memory: 64Mi}
  volumeMounts:
    - {name: storage, mountPath: /volume}
{{ include "coolify.prepareCa" . }}
{{- end }}

{{/* Adds the certificates of extraCa to the public ones, for every program in the image. */}}
{{- define "coolify.prepareCa" -}}
{{- if .Values.extraCa.configMap }}
- name: prepare-ca
  image: {{ include "coolify.image" . | quote }}
  imagePullPolicy: {{ .Values.image.pullPolicy }}
  securityContext: {{- include "coolify.containerSecurity" . | nindent 4 }}
  command: [sh, -c]
  args: ["cat /etc/ssl/certs/ca-certificates.crt /extra/ca.crt > /ca/ca-certificates.crt"]
  resources:
    requests: {cpu: 10m, memory: 16Mi}
    limits: {memory: 64Mi}
  volumeMounts:
    - {name: ca, mountPath: /ca}
    - {name: extra-ca, mountPath: /extra/ca.crt, subPath: {{ .Values.extraCa.key }}, readOnly: true}
{{- end }}
{{- end }}

{{/* No pod starts on a database that its version cannot use. */}}
{{- define "coolify.awaitSchema" -}}
{{- include "coolify.prepare" .root }}
- name: await-schema
  {{- include "coolify.container" (dict "root" .root "role" "init") | nindent 2 }}
  {{- include "coolify.run" (dict "run" (list "php" "artisan" "kubernetes:await-schema")) | nindent 2 }}
  resources:
    requests: {cpu: 20m, memory: 96Mi}
    limits: {memory: 512Mi}
{{- end }}

{{- define "coolify.podAnnotations" -}}
checksum/config: {{ include (print .root.Template.BasePath "/config.yaml") .root | sha256sum }}
{{- end }}
