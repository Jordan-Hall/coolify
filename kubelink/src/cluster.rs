//! Requests to one API server, with limits on what an answer may take in memory.

use std::time::Duration;

use http::{Method, Request};
use http_body_util::{BodyExt, LengthLimitError, Limited};
use kube::{Client, client::Body, core::Status};
use serde_json::Value;

use crate::error::{Code, Error};

const TIMEOUT: Duration = Duration::from_secs(30);
const MAX_ANSWER: usize = 64 * 1024 * 1024;
const MAX_FAILURE: usize = 64 * 1024;

pub const JSON: &str = "application/json";

#[derive(Clone)]
pub struct Cluster {
    client: Client,
    /// How long an answer may take. Streams have this limit only for their start.
    timeout: Duration,
    max_answer: usize,
}

impl Cluster {
    pub fn new(client: Client) -> Self {
        Self {
            client,
            timeout: TIMEOUT,
            max_answer: MAX_ANSWER,
        }
    }

    pub fn client(&self) -> &Client {
        &self.client
    }

    pub async fn get(&self, path: &str) -> Result<Value, Error> {
        self.send(Method::GET, path, JSON, Vec::new()).await
    }

    pub async fn send(
        &self,
        method: Method,
        path: &str,
        content_type: &str,
        body: Vec<u8>,
    ) -> Result<Value, Error> {
        let request = Request::builder()
            .method(method)
            .uri(path)
            .header("accept", JSON)
            .header("content-type", content_type)
            .body(Body::from(body))
            .map_err(|_| Error::invalid("The request is not valid."))?;
        let answer = async {
            let response = self.client.send(request).await?;
            let status = response.status();
            let body = Limited::new(response.into_body(), self.max_answer);
            let bytes = body.collect().await.map_err(interrupted)?.to_bytes();
            if !status.is_success() {
                return Err(failure(status.as_u16(), &bytes));
            }
            serde_json::from_slice(&bytes).map_err(|_| {
                Error::new(
                    Code::Refused,
                    "The answer of the cluster is not valid JSON.",
                )
            })
        };
        self.in_time(answer).await
    }

    /// Opens an answer that goes on, such as a watch or a log.
    pub async fn stream(&self, path: &str) -> Result<http::Response<Body>, Error> {
        let request = Request::get(path)
            .body(Body::empty())
            .map_err(|_| Error::invalid("The request is not valid."))?;
        let answer = async {
            let response = self.client.send(request).await?;
            let status = response.status();
            if status.is_success() {
                return Ok(response);
            }
            let body = Limited::new(response.into_body(), MAX_FAILURE)
                .collect()
                .await;
            let bytes = body.map(|b| b.to_bytes()).unwrap_or_default();
            Err(failure(status.as_u16(), &bytes))
        };
        self.in_time(answer).await
    }

    async fn in_time<T>(&self, answer: impl Future<Output = Result<T, Error>>) -> Result<T, Error> {
        tokio::time::timeout(self.timeout, answer)
            .await
            .unwrap_or_else(|_| {
                Err(Error::new(
                    Code::Unreachable,
                    "The cluster did not answer in time.",
                ))
            })
    }

    #[cfg(test)]
    pub fn limited(mut self, timeout: Duration, max_answer: usize) -> Self {
        (self.timeout, self.max_answer) = (timeout, max_answer);
        self
    }
}

fn interrupted(error: Box<dyn std::error::Error + Send + Sync>) -> Error {
    if error.is::<LengthLimitError>() {
        return Error::new(Code::TooLarge, "The answer of the cluster is too large.");
    }
    Error::new(
        Code::Unreachable,
        format!("The answer of the cluster ended early: {error}"),
    )
}

/// A proxy before the API server answers with text or HTML, so the body can be anything.
pub fn failure(code: u16, body: &[u8]) -> Error {
    let mut status = serde_json::from_slice::<Status>(body).unwrap_or_default();
    status.code = code;
    if status.message.is_empty() {
        let text: String = String::from_utf8_lossy(body)
            .trim()
            .chars()
            .take(300)
            .collect();
        status.message = format!("HTTP {code} {text}").trim().to_owned();
    }
    Error::from(status)
}

#[cfg(test)]
pub mod tests {
    use super::*;
    use crate::error::Conflict;
    use axum::{Json, Router, http::StatusCode, routing::get};
    use serde_json::json;

    /// A cluster whose API server is the given router.
    pub fn fake(router: Router) -> Cluster {
        Cluster::new(Client::new(router, "default"))
    }

    async fn answer(status: u16, body: &'static str) -> Error {
        let status = StatusCode::from_u16(status).unwrap();
        let router = Router::new().route("/x", get(move || async move { (status, body) }));
        fake(router).get("/x").await.unwrap_err()
    }

    #[tokio::test]
    async fn reads_an_answer() {
        let router = Router::new().route("/x", get(|| async { Json(json!({"a": 1})) }));
        assert_eq!(fake(router).get("/x").await.unwrap(), json!({"a": 1}));
    }

    #[tokio::test]
    async fn tells_failures_apart() {
        for (status, code) in [
            (400, Code::Refused),
            (401, Code::BadCredential),
            (403, Code::Forbidden),
            (404, Code::NotFound),
            (409, Code::Conflict),
            (410, Code::Expired),
            (413, Code::TooLarge),
            (422, Code::Invalid),
            (429, Code::Busy),
            (500, Code::Unreachable),
            (503, Code::Unreachable),
        ] {
            let error = answer(status, r#"{"kind":"Status","message":"why"}"#).await;
            assert_eq!((error.code, error.message.as_str()), (code, "why"));
        }
    }

    #[tokio::test]
    async fn understands_an_answer_of_a_proxy() {
        let error = answer(502, "<html>Bad Gateway</html>").await;
        assert_eq!(error.code, Code::Unreachable);
        assert_eq!(error.message, "HTTP 502 <html>Bad Gateway</html>");
    }

    #[tokio::test]
    async fn names_the_fields_of_a_conflict() {
        let body = r#"{"message":"Apply failed","details":{"causes":[
            {"reason":"FieldManagerConflict","message":"conflict with \"helm\"","field":".spec.replicas"},
            {"reason":"Other","field":"x"}]}}"#;
        let expected = Conflict {
            field: ".spec.replicas".into(),
            message: "conflict with \"helm\"".into(),
        };
        assert_eq!(answer(409, body).await.conflicts, [expected]);
    }

    #[tokio::test]
    async fn refuses_an_answer_that_is_not_json() {
        assert_eq!(answer(200, "hello").await.code, Code::Refused);
    }

    #[tokio::test]
    async fn stops_reading_an_answer_that_is_too_large() {
        let router = Router::new().route("/x", get(|| async { Json("x".repeat(100)) }));
        let cluster = fake(router).limited(TIMEOUT, 50);
        assert_eq!(cluster.get("/x").await.unwrap_err().code, Code::TooLarge);
    }

    #[tokio::test]
    async fn does_not_wait_forever() {
        let router = Router::new().route("/x", get(std::future::pending::<String>));
        let cluster = fake(router).limited(Duration::from_millis(20), 50);
        assert_eq!(cluster.get("/x").await.unwrap_err().code, Code::Unreachable);
        assert_eq!(
            cluster.stream("/x").await.unwrap_err().code,
            Code::Unreachable
        );
    }

    #[tokio::test]
    async fn tells_why_a_stream_does_not_open() {
        let refusal = (StatusCode::FORBIDDEN, r#"{"message":"no"}"#);
        let router = Router::new().route("/x", get(move || async move { refusal }));
        let error = fake(router).stream("/x").await.unwrap_err();
        assert_eq!(
            (error.code, error.message.as_str()),
            (Code::Forbidden, "no")
        );
    }
}
