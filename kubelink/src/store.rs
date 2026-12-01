//! What kubelink saw of one cluster: the objects, the changes since any earlier read, and how current each resource is.

use std::collections::{BTreeMap, HashMap, HashSet, VecDeque};
use std::sync::{Mutex, MutexGuard};
use std::time::{SystemTime, UNIX_EPOCH};

use serde::Serialize;
use serde_json::Value;

/// Older deletions are forgotten: a reader that missed them reads everything again.
const TOMBSTONES: usize = 50_000;

/// One kind of object in one API version.
#[derive(Debug, Clone, PartialEq, Eq, Hash, PartialOrd, Ord, Serialize)]
pub struct Resource {
    pub group: String,
    pub version: String,
    pub plural: String,
    pub kind: String,
    pub namespaced: bool,
}

impl Resource {
    pub fn api_version(&self) -> String {
        if self.group.is_empty() {
            self.version.clone()
        } else {
            format!("{}/{}", self.group, self.version)
        }
    }

    /// The URL path of the collection, over all namespaces or in one.
    pub fn path(&self, namespace: Option<&str>) -> String {
        let root = if self.group.is_empty() {
            "/api"
        } else {
            "/apis"
        };
        match namespace.filter(|_| self.namespaced) {
            Some(ns) => format!(
                "{root}/{}/namespaces/{ns}/{}",
                self.api_version(),
                self.plural
            ),
            None => format!("{root}/{}/{}", self.api_version(), self.plural),
        }
    }
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum State {
    /// The first list did not finish.
    Syncing,
    Live,
    /// The objects are the last known ones. They are not gone.
    Stale,
    /// The credential may not read this resource.
    Denied,
}

#[derive(Debug, Clone, Serialize)]
pub struct Sync {
    pub state: State,
    /// Unix time of the last proof that the objects are current.
    pub seen_at: Option<u64>,
    pub error: Option<String>,
}

#[derive(Debug, Clone, Serialize)]
pub struct ResourceSync {
    #[serde(flatten)]
    pub resource: Resource,
    #[serde(flatten)]
    pub sync: Sync,
}

#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct Object {
    pub api_version: String,
    pub plural: String,
    pub object: Value,
}

/// One page of changes. `full` tells that the reader must forget what it had before.
#[derive(Debug, Serialize)]
pub struct Page {
    pub epoch: String,
    pub cursor: u64,
    pub full: bool,
    pub more: bool,
    pub objects: Vec<Object>,
    pub deleted: Vec<String>,
}

struct Entry {
    resource: Resource,
    object: Value,
    version: u64,
}

#[derive(Default)]
struct Inner {
    version: u64,
    /// Deletions up to this version are forgotten.
    horizon: u64,
    objects: HashMap<String, Entry>,
    /// Version to uid. Each object is here once, with its last change.
    changes: BTreeMap<u64, String>,
    deleted: VecDeque<(u64, String)>,
    syncs: BTreeMap<Resource, Sync>,
}

pub struct Store {
    epoch: String,
    inner: Mutex<Inner>,
}

pub fn now() -> u64 {
    SystemTime::now()
        .duration_since(UNIX_EPOCH)
        .map_or(0, |d| d.as_secs())
}

/// The store keeps no managed fields and no contents of Secrets and ConfigMaps. Nobody needs them in a list.
pub fn trim(resource: &Resource, object: &mut Value) {
    if let Some(metadata) = object.get_mut("metadata").and_then(Value::as_object_mut) {
        metadata.remove("managedFields");
        if let Some(annotations) = metadata
            .get_mut("annotations")
            .and_then(Value::as_object_mut)
        {
            // It repeats the whole object, with the contents of a Secret.
            annotations.remove("kubectl.kubernetes.io/last-applied-configuration");
        }
    }
    if resource.group.is_empty()
        && matches!(resource.plural.as_str(), "secrets" | "configmaps")
        && let Some(map) = object.as_object_mut()
    {
        for field in ["data", "stringData", "binaryData"] {
            map.remove(field);
        }
    }
}

fn uid(object: &Value) -> Option<&str> {
    object["metadata"]["uid"]
        .as_str()
        .filter(|uid| !uid.is_empty())
}

impl Inner {
    fn put(&mut self, resource: &Resource, mut object: Value) {
        let Some(uid) = uid(&object).map(str::to_owned) else {
            return;
        };
        trim(resource, &mut object);
        if let Some(old) = self.objects.get(&uid) {
            if old.object == object && old.resource == *resource {
                return;
            }
            self.changes.remove(&old.version);
        }
        self.version += 1;
        self.changes.insert(self.version, uid.clone());
        let entry = Entry {
            resource: resource.clone(),
            object,
            version: self.version,
        };
        self.objects.insert(uid, entry);
    }

    fn remove(&mut self, uid: &str) {
        let Some(old) = self.objects.remove(uid) else {
            return;
        };
        self.changes.remove(&old.version);
        self.version += 1;
        self.deleted.push_back((self.version, uid.to_owned()));
        if self.deleted.len() > TOMBSTONES
            && let Some((version, _)) = self.deleted.pop_front()
        {
            self.horizon = version;
        }
    }
}

impl Store {
    /// The epoch must be different for each store, so a reader notices a restart.
    pub fn new(epoch: String) -> Self {
        Self {
            epoch,
            inner: Mutex::default(),
        }
    }

    /// A panic in another thread leaves complete values behind, because every change is one call.
    fn lock(&self) -> MutexGuard<'_, Inner> {
        self.inner.lock().unwrap_or_else(|e| e.into_inner())
    }

    pub fn put(&self, resource: &Resource, object: Value) {
        self.lock().put(resource, object);
    }

    pub fn remove(&self, object: &Value) {
        if let Some(uid) = uid(object) {
            self.lock().remove(uid);
        }
    }

    /// The result of a complete list: whatever is not in it is gone.
    pub fn replace(&self, resource: &Resource, objects: Vec<Value>) {
        let mut inner = self.lock();
        let mut gone: HashSet<String> = inner
            .objects
            .iter()
            .filter(|(_, entry)| entry.resource == *resource)
            .map(|(uid, _)| uid.clone())
            .collect();
        for object in objects {
            if let Some(uid) = uid(&object) {
                gone.remove(uid);
            }
            inner.put(resource, object);
        }
        for uid in gone {
            inner.remove(&uid);
        }
    }

    /// The cluster does not have the resource any more, so none of its objects exist.
    pub fn drop_resource(&self, resource: &Resource) {
        self.replace(resource, Vec::new());
        self.lock().syncs.remove(resource);
    }

    pub fn mark(&self, resource: &Resource, state: State, error: Option<String>) {
        let mut inner = self.lock();
        let before = inner.syncs.get(resource).and_then(|s| s.seen_at);
        let seen_at = if state == State::Live {
            Some(now())
        } else {
            before
        };
        let sync = Sync {
            state,
            seen_at,
            error,
        };
        inner.syncs.insert(resource.clone(), sync);
    }

    pub fn syncs(&self) -> Vec<ResourceSync> {
        let inner = self.lock();
        let sync = |(r, s): (&Resource, &Sync)| ResourceSync {
            resource: r.clone(),
            sync: s.clone(),
        };
        inner.syncs.iter().map(sync).collect()
    }

    /// The changes after `cursor`, at most `limit` objects and about `bytes` of JSON, but always at least one.
    pub fn changes(&self, epoch: &str, cursor: u64, limit: usize, bytes: usize) -> Page {
        let inner = self.lock();
        let full = epoch != self.epoch || cursor > inner.version || cursor < inner.horizon;
        let since = if full { 0 } else { cursor };
        let (mut objects, mut size, mut end, mut more) = (Vec::new(), 0, since, false);
        for (version, uid) in inner.changes.range(since + 1..) {
            let entry = &inner.objects[uid];
            let length = entry.object.to_string().len();
            if !objects.is_empty() && (objects.len() >= limit || size + length > bytes) {
                more = true;
                break;
            }
            size += length;
            end = *version;
            objects.push(Object {
                api_version: entry.resource.api_version(),
                plural: entry.resource.plural.clone(),
                object: entry.object.clone(),
            });
        }
        if !more {
            end = inner.version;
        }
        // A reader that starts again forgets everything, so it has nothing to delete.
        let deleted = inner
            .deleted
            .iter()
            .filter(|(version, _)| !full && *version > since && *version <= end)
            .map(|(_, uid)| uid.clone())
            .collect();
        Page {
            epoch: self.epoch.clone(),
            cursor: end,
            full,
            more,
            objects,
            deleted,
        }
    }
}

#[cfg(test)]
pub mod tests {
    use super::*;
    use serde_json::json;

    const ALL: usize = usize::MAX;

    pub fn resource(plural: &str) -> Resource {
        Resource {
            group: String::new(),
            version: "v1".into(),
            plural: plural.into(),
            kind: "Thing".into(),
            namespaced: plural != "nodes",
        }
    }

    pub fn pods() -> Resource {
        resource("pods")
    }

    pub fn pod(uid: &str, version: u32) -> Value {
        json!({"metadata": {"uid": uid, "name": uid, "namespace": "default", "resourceVersion": version.to_string()}})
    }

    fn store() -> Store {
        Store::new("e1".into())
    }

    pub fn uids(page: &Page) -> Vec<&str> {
        let uid = |o: &Object| o.object["metadata"]["uid"].as_str().unwrap().to_owned();
        let mut all: Vec<String> = page.objects.iter().map(uid).collect();
        all.drain(..).map(|s| &*s.leak()).collect()
    }

    #[test]
    fn builds_the_path_of_a_resource() {
        let deployments = Resource {
            group: "apps".into(),
            ..resource("deployments")
        };
        assert_eq!(pods().path(None), "/api/v1/pods");
        assert_eq!(pods().path(Some("a")), "/api/v1/namespaces/a/pods");
        assert_eq!(
            deployments.path(Some("a")),
            "/apis/apps/v1/namespaces/a/deployments"
        );
        assert_eq!(resource("nodes").path(Some("a")), "/api/v1/nodes");
    }

    #[test]
    fn gives_a_new_reader_everything_and_then_only_changes() {
        let store = store();
        store.put(&pods(), pod("a", 1));
        store.put(&pods(), pod("b", 1));
        let first = store.changes("", 0, 100, ALL);
        assert!(first.full && !first.more);
        assert_eq!(uids(&first), ["a", "b"]);

        store.put(&pods(), pod("a", 2));
        store.remove(&pod("b", 2));
        let second = store.changes("e1", first.cursor, 100, ALL);
        assert!(!second.full);
        assert_eq!(uids(&second), ["a"]);
        assert_eq!(second.deleted, ["b"]);
        assert!(
            store
                .changes("e1", second.cursor, 100, ALL)
                .objects
                .is_empty()
        );
    }

    #[test]
    fn an_unchanged_object_is_no_change() {
        let store = store();
        store.put(&pods(), pod("a", 1));
        let cursor = store.changes("", 0, 9, ALL).cursor;
        store.put(&pods(), pod("a", 1));
        assert_eq!(store.changes("e1", cursor, 9, ALL).cursor, cursor);
    }

    #[test]
    fn reads_in_pages_without_losing_a_change_between_them() {
        let store = store();
        for i in 0..5 {
            store.put(&pods(), pod(&format!("p{i}"), 1));
        }
        let first = store.changes("", 0, 2, ALL);
        assert!(first.more);
        assert_eq!(uids(&first), ["p0", "p1"]);
        store.put(&pods(), pod("p0", 2));
        store.remove(&pod("p1", 1));
        store.remove(&pod("p4", 1));
        let (mut cursor, mut seen, mut deleted) = (first.cursor, Vec::new(), Vec::new());
        loop {
            let page = store.changes("e1", cursor, 2, ALL);
            seen.extend(uids(&page).into_iter().map(str::to_owned));
            deleted.extend(page.deleted);
            cursor = page.cursor;
            if !page.more {
                break;
            }
        }
        assert_eq!(seen, ["p2", "p3", "p0"]);
        assert_eq!(deleted, ["p1", "p4"]);
    }

    #[test]
    fn a_reader_of_an_empty_cluster_hears_of_every_deletion() {
        let store = store();
        let empty = store.changes("", 0, 9, ALL);
        store.put(&pods(), pod("a", 1));
        store.remove(&pod("a", 1));
        let page = store.changes(&empty.epoch, empty.cursor, 9, ALL);
        assert!(!page.full);
        assert_eq!(page.deleted, ["a"]);
    }

    #[test]
    fn a_page_ends_at_its_size_but_always_moves_on() {
        let store = store();
        store.put(&pods(), pod("a", 1));
        store.put(&pods(), pod("b", 1));
        let first = store.changes("", 0, 100, 1);
        assert_eq!(uids(&first), ["a"]);
        assert_eq!(uids(&store.changes("e1", first.cursor, 100, 1)), ["b"]);
    }

    #[test]
    fn a_reader_from_before_a_restart_reads_everything_again() {
        let store = store();
        store.put(&pods(), pod("a", 1));
        assert!(store.changes("older", 1, 9, ALL).full);
        assert!(store.changes("e1", 99, 9, ALL).full);
    }

    #[test]
    fn a_reader_that_missed_forgotten_deletions_reads_everything_again() {
        let store = store();
        for i in 0..=TOMBSTONES {
            let object = pod(&format!("p{i}"), 1);
            store.put(&pods(), object.clone());
            store.remove(&object);
        }
        assert!(store.changes("e1", 1, 9, ALL).full);
        assert!(!store.changes("e1", 2, 9, ALL).full);
    }

    #[test]
    fn a_complete_list_removes_what_is_gone_and_leaves_other_resources() {
        let store = store();
        store.put(&resource("nodes"), pod("n", 1));
        store.replace(&pods(), vec![pod("a", 1), pod("b", 1)]);
        let cursor = store.changes("", 0, 9, ALL).cursor;
        store.replace(&pods(), vec![pod("b", 1)]);
        let page = store.changes("e1", cursor, 9, ALL);
        assert_eq!(page.deleted, ["a"]);
        assert!(page.objects.is_empty());
        store.drop_resource(&pods());
        assert_eq!(uids(&store.changes("", 0, 9, ALL)), ["n"]);
    }

    #[test]
    fn a_lost_connection_keeps_the_objects_and_the_time() {
        let store = store();
        store.mark(&pods(), State::Syncing, None);
        assert_eq!(store.syncs()[0].sync.seen_at, None);
        store.replace(&pods(), vec![pod("a", 1)]);
        store.mark(&pods(), State::Live, None);
        let seen = store.syncs()[0].sync.seen_at;
        assert!(seen.is_some());
        store.mark(&pods(), State::Stale, Some("gone".into()));
        let sync = store.syncs().remove(0).sync;
        assert_eq!((sync.state, sync.seen_at), (State::Stale, seen));
        assert_eq!(sync.error.as_deref(), Some("gone"));
        assert_eq!(store.changes("", 0, 9, ALL).objects.len(), 1);
    }

    #[test]
    fn keeps_no_secret_contents() {
        for plural in ["secrets", "configmaps"] {
            let store = store();
            let mut object = pod("s", 1);
            for field in ["data", "stringData", "binaryData"] {
                object[field] = json!({"password": "hidden"});
            }
            object["metadata"]["managedFields"] = json!(["hidden"]);
            object["metadata"]["annotations"] = json!({"kubectl.kubernetes.io/last-applied-configuration": "hidden", "note": "kept"});
            store.put(&resource(plural), object);
            let text = store.changes("", 0, 9, ALL).objects[0].object.to_string();
            assert!(!text.contains("hidden") && text.contains("kept"), "{text}");
        }
    }

    #[test]
    fn keeps_the_data_of_other_groups() {
        let store = store();
        let mut object = pod("s", 1);
        object["data"] = json!("kept");
        let other = Resource {
            group: "example.com".into(),
            ..resource("secrets")
        };
        store.put(&other, object);
        assert_eq!(
            store.changes("", 0, 9, ALL).objects[0].object["data"],
            "kept"
        );
    }
}
