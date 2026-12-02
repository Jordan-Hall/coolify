# 1. Applications on Kubernetes are a runtime with their own tables

Status: accepted

Coolify has two runtimes: Docker, and the Node clusters of v5. Kubernetes is a third. It has its own tables
(`kubernetes_workloads`, `kubernetes_volumes`, `kubernetes_deployments`) and its own services, and adds no branch to
`ApplicationDeploymentJob` or to the checks for Swarm. An installation that does not use Kubernetes runs the code it
always ran.

- A `WorkloadSpec` is everything that decides what a workload is made of. The same spec gives the same objects. Each
  deployment keeps its spec, encrypted, so what ran before can be put back exactly.
- `DeployWorkload` is the only way to change what runs. It asks whether the team may deploy in that namespace, and the
  rollout asks again at every step.
- `Rollout` does one step at a time and each step can be repeated. A lost worker costs time and no state. Another worker
  goes on after 15 minutes.
- Objects are written by server-side apply as `coolify`. An object that is not from the application is never taken over
  and never removed. A field that someone else changed stops the deployment, except the number of pods.
- A claim is never removed by a deployment.
- A deployment that fails puts back the version before it. Old pods serve until new ones are ready.
