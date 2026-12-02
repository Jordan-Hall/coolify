//! Every failure that kubelink reports, as one JSON shape.

use axum::{
    Json,
    http::StatusCode,
    response::{IntoResponse, Response},
};
use serde::Serialize;
use serde_json::json;

/// What went wrong. Coolify decides from this code, never from the text.
#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum Code {
    /// The token of Coolify is wrong.
    Unauthorized,
    /// kubelink restarted or never had this cluster: Coolify must connect it again.
    UnknownCluster,
    /// The request itself is wrong.
    Invalid,
    /// The request or the answer is larger than its limit.
    TooLarge,
    /// Too many streams are open.
    Busy,
    /// The cluster does not answer.
    Unreachable,
    /// The cluster does not accept the credential.
    BadCredential,
    /// The credential may not do this.
    Forbidden,
    NotFound,
    /// Another manager owns the field, or the object changed.
    Conflict,
    /// The position in the changes is too old: list again.
    Expired,
    /// The cluster refused or failed the request.
    Refused,
}

impl Code {
    fn status(self) -> StatusCode {
        match self {
            Code::Unauthorized => StatusCode::UNAUTHORIZED,
            Code::UnknownCluster => StatusCode::PRECONDITION_REQUIRED,
            Code::Invalid => StatusCode::UNPROCESSABLE_ENTITY,
            Code::TooLarge => StatusCode::PAYLOAD_TOO_LARGE,
            Code::Busy => StatusCode::TOO_MANY_REQUESTS,
            Code::Unreachable => StatusCode::BAD_GATEWAY,
            Code::BadCredential => StatusCode::FAILED_DEPENDENCY,
            Code::Forbidden => StatusCode::FORBIDDEN,
            Code::NotFound => StatusCode::NOT_FOUND,
            Code::Conflict => StatusCode::CONFLICT,
            Code::Expired => StatusCode::GONE,
            Code::Refused => StatusCode::BAD_REQUEST,
        }
    }
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct Error {
    pub code: Code,
    pub message: String,
    /// The fields that other managers own.
    pub conflicts: Vec<Conflict>,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize)]
pub struct Conflict {
    pub field: String,
    pub message: String,
}

impl Error {
    pub fn new(code: Code, message: impl Into<String>) -> Self {
        Self {
            code,
            message: message.into(),
            conflicts: Vec::new(),
        }
    }

    pub fn invalid(message: impl Into<String>) -> Self {
        Self::new(Code::Invalid, message)
    }
}

impl From<kube::Error> for Error {
    fn from(error: kube::Error) -> Self {
        match error {
            kube::Error::Api(status) => Self::from(*status),
            kube::Error::SerdeError(e) => {
                Self::new(Code::Refused, format!("The answer is not valid: {e}"))
            }
            other => Self::new(Code::Unreachable, chain(&other)),
        }
    }
}

impl From<kube::core::Status> for Error {
    fn from(status: kube::core::Status) -> Self {
        let code = match status.code {
            401 => Code::BadCredential,
            403 => Code::Forbidden,
            404 => Code::NotFound,
            409 => Code::Conflict,
            410 => Code::Expired,
            413 => Code::TooLarge,
            429 => Code::Busy,
            422 => Code::Invalid,
            // The API server lost its database or a webhook: another try can help.
            500..=599 => Code::Unreachable,
            _ => Code::Refused,
        };
        let conflicts = status
            .details
            .iter()
            .flat_map(|details| &details.causes)
            .filter(|cause| cause.reason == "FieldManagerConflict")
            .map(|cause| Conflict {
                field: cause.field.clone(),
                message: cause.message.clone(),
            })
            .collect();
        Self {
            code,
            message: status.message,
            conflicts,
        }
    }
}

/// The message with all its causes: "connect failed: certificate has expired".
fn chain(error: &dyn std::error::Error) -> String {
    let mut text = error.to_string();
    let mut next = error.source();
    while let Some(cause) = next {
        let cause_text = cause.to_string();
        if !text.contains(&cause_text) {
            text = format!("{text}: {cause_text}");
        }
        next = cause.source();
    }
    text
}

impl IntoResponse for Error {
    fn into_response(self) -> Response {
        let body = json!({"error": {"code": self.code, "message": self.message, "conflicts": self.conflicts}});
        (self.code.status(), Json(body)).into_response()
    }
}
