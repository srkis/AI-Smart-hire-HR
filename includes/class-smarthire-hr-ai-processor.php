<?php
// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class SmartHire_HR_AI_Processor {
    public static function analyze( $cv_url, $job_description ) {
        delete_transient( 'smarthire_hr_last_fallback' );

        $api_key = trim( (string) get_option( 'smarthire_hr_gemini_api_key', '' ) );
        $model   = trim( (string) get_option( 'smarthire_hr_gemini_model', 'gemini-2.5-flash' ) );

        if ( empty( $api_key ) ) {
            return self::fallback_stub( $cv_url, $job_description );
        }

        // Extract job requirements first (strictly dynamic)
        $job_req = self::extract_job_requirements( $job_description, $model, $api_key );
        $job_weights = array();
        if ( is_array( $job_req ) && ! empty( $job_req['skills'] ) ) {
            $job_weights = self::job_skills_to_weights( $job_req['skills'] );
        }
        if ( empty( $job_weights ) ) {
            return array(
                'match_score' => 0.0,
                'ai_summary'  => 'Unable to derive job requirements; match score set to 0.',
                'details'     => array(
                    'mode' => 'no_job_skills',
                    'weights_count' => 0,
                    'job_weights' => new \stdClass(),
                    'candidate_skills' => new \stdClass(),
                    'matched' => array(),
                ),
            );
        }

        // Download candidate PDF
        $response = wp_remote_get( $cv_url, array( 'timeout' => 30 ) );
        if ( is_wp_error( $response ) ) { return self::fallback_stub( $cv_url, $job_description ); }
        $code = wp_remote_retrieve_response_code( $response );
        if ( $code < 200 || $code >= 300 ) { return self::fallback_stub( $cv_url, $job_description ); }
        $body = wp_remote_retrieve_body( $response );
        if ( empty( $body ) ) { return self::fallback_stub( $cv_url, $job_description ); }
        $bytes_len = strlen( $body );
        if ( $bytes_len > 20 * 1024 * 1024 ) { return self::fallback_stub( $cv_url, $job_description ); }
        $pdf_b64 = base64_encode( $body );

        // Extract candidate skills with levels via Gemini (without job text to avoid leakage)
        $cand_prompt = self::build_candidate_extraction_prompt();
        $cand_json = self::call_gemini_json( $model, $api_key, $pdf_b64, $cand_prompt );
        if ( ! is_array( $cand_json ) || empty( $cand_json['skills'] ) ) {
            return self::fallback_stub( $cv_url, $job_description );
        }
        $skills_with_levels = array();
        foreach ( (array) $cand_json['skills'] as $entry ) {
            if ( ! is_array( $entry ) ) { continue; }
            $name = isset( $entry['name'] ) ? self::normalize_skill( (string) $entry['name'] ) : '';
            $level = isset( $entry['level'] ) ? strtolower( trim( (string) $entry['level'] ) ) : 'basic';
            if ( $name === '' ) { continue; }
            $skills_with_levels[] = array( 'name' => $name, 'level' => $level );
        }
        $summary = isset( $cand_json['summary'] ) && is_string( $cand_json['summary'] ) ? trim( $cand_json['summary'] ) : '';

        // Build candidate skill map once
        $candidate_map = self::build_candidate_skill_map( $skills_with_levels );

        // Compute alignment
        list( $score, $matched ) = self::compute_score_from_maps( $candidate_map, $job_weights );
        if ( $summary === '' ) { $summary = 'AI summary unavailable.'; }

        return array(
            'match_score' => round( $score, 2 ),
            'ai_summary'  => $summary,
            'details'     => array(
                'mode' => 'job_only',
                'weights_count' => count( $job_weights ),
                'job_weights' => (object) $job_weights,
                'candidate_skills' => (object) $candidate_map,
                'matched' => $matched,
            ),
        );
    }

    private static function build_candidate_skill_map( array $skills_with_levels ) {
        $level_factor = array( 'none' => 0.0, 'basic' => 0.5, 'intermediate' => 0.8, 'advanced' => 1.0 );
        $candidate = array();
        foreach ( $skills_with_levels as $entry ) {
            $name = self::canonicalize( $entry['name'] );
            $level = isset( $entry['level'] ) ? $entry['level'] : 'basic';
            $factor = isset( $level_factor[ $level ] ) ? $level_factor[ $level ] : 0.5;
            if ( ! isset( $candidate[ $name ] ) || $factor > $candidate[ $name ] ) { $candidate[ $name ] = $factor; }
        }
        return $candidate;
    }

    private static function compute_score_from_maps( array $candidate_map, array $job_weights ) {
        $total_required = array_sum( $job_weights );
        if ( $total_required <= 0 ) { return array( 0.0, array() ); }
        $matched = array();
        $acc = 0.0;
        foreach ( $job_weights as $skill => $w ) {
            $best = 0.0; $best_match = '';
            foreach ( $candidate_map as $cskill => $f ) {
                if ( $cskill === $skill || strpos( $cskill, $skill ) !== false || strpos( $skill, $cskill ) !== false ) {
                    if ( $f > $best ) { $best = $f; $best_match = $cskill; }
                }
            }
            if ( $best > 0 ) {
                $acc += $w * $best;
                $matched[] = array( 'required' => $skill, 'candidate' => $best_match, 'weight' => $w, 'factor' => $best );
            }
        }
        $score = (float) ( 100.0 * $acc / $total_required );
        return array( $score, $matched );
    }

    private static function call_gemini_json( $model, $api_key, $pdf_b64_or_null, $prompt_text ) {
        $endpoint = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode( $model ) . ':generateContent?key=' . rawurlencode( $api_key );
        $parts = array();
        if ( $pdf_b64_or_null !== null ) {
            $parts[] = array(
                'inlineData' => array(
                    'mimeType' => 'application/pdf',
                    'data'     => $pdf_b64_or_null,
                )
            );
        }
        $parts[] = array( 'text' => $prompt_text );
        $payload = array( 'contents' => array( array( 'parts' => $parts ) ) );
        $api_response = wp_remote_post( $endpoint, array(
            'headers' => array( 'Content-Type' => 'application/json' ),
            'body'    => wp_json_encode( $payload ),
            'timeout' => 60,
        ) );
        if ( is_wp_error( $api_response ) ) { return null; }
        $api_code = wp_remote_retrieve_response_code( $api_response );
        $api_body = wp_remote_retrieve_body( $api_response );
        if ( $api_code < 200 || $api_code >= 300 || empty( $api_body ) ) { return null; }
        $decoded = json_decode( $api_body, true );
        $text = self::extract_text_from_gemini( $decoded );
        if ( empty( $text ) ) { return null; }
        $json_text = self::extract_json_string( $text );
        $as_json = json_decode( $json_text, true );
        return is_array( $as_json ) ? $as_json : null;
    }

    private static function build_candidate_extraction_prompt() {
        $instruction = 'Task: Read the attached candidate CV (PDF). Extract a normalized list of technical and professional skills, frameworks, tools and domains mentioned in the CV. '
            . 'Do NOT infer skills from outside sources. '
            . 'Output ONLY strict JSON (no extra text) with keys: '
            . '{"skills": [{"name": string, "level": "none"|"basic"|"intermediate"|"advanced"}], "summary": string}. '
            . 'Make "name" lowercase, short phrases (e.g. "windows 10", "office 365", "active directory", "ticketing system", "dns", "dhcp", "subnetting", "itil", "javascript", "java", "react", "spring", "hr", "customer support"). '
            . 'Infer level if hinted (beginner/basic/intermediate/advanced); default to "basic" if unknown.';
        return $instruction;
    }

    private static function extract_job_requirements( $job_description, $model, $api_key ) {
        $job_desc = trim( wp_strip_all_tags( (string) $job_description ) );
        if ( $job_desc === '' ) { return null; }
        $prompt = 'Task: From the following job description, extract the core required skills and assign priority. '
            . 'Output ONLY strict JSON with: {"skills": [{"name": string, "priority": "must"|"high"|"medium"|"low"}]}. '
            . 'Normalize names to lowercase short phrases; use concrete skills (technologies, tools, domains, certifications, languages), not soft skills.\n\n'
            . $job_desc;
        $json = self::call_gemini_json( $model, $api_key, null, $prompt );
        if ( ! is_array( $json ) || empty( $json['skills'] ) ) { return null; }
        $out = array();
        foreach ( (array) $json['skills'] as $entry ) {
            if ( ! is_array( $entry ) ) { continue; }
            $name = isset( $entry['name'] ) ? self::normalize_skill( (string) $entry['name'] ) : '';
            $priority = isset( $entry['priority'] ) ? strtolower( trim( (string) $entry['priority'] ) ) : 'medium';
            if ( $name === '' ) { continue; }
            $out[] = array( 'name' => $name, 'priority' => $priority );
        }
        return array( 'skills' => $out );
    }

    private static function job_skills_to_weights( array $job_skills_with_priority ) {
        $priority_weight = array( 'must' => 10, 'high' => 7, 'medium' => 4, 'low' => 2 );
        $weights = array();
        foreach ( $job_skills_with_priority as $entry ) {
            if ( ! is_array( $entry ) ) { continue; }
            $name = isset( $entry['name'] ) ? self::canonicalize( (string) $entry['name'] ) : '';
            $priority = isset( $entry['priority'] ) ? strtolower( trim( (string) $entry['priority'] ) ) : 'medium';
            $w = isset( $priority_weight[ $priority ] ) ? $priority_weight[ $priority ] : $priority_weight['medium'];
            if ( $name === '' ) { continue; }
            if ( ! isset( $weights[ $name ] ) || $w > $weights[ $name ] ) { $weights[ $name ] = $w; }
        }
        return $weights;
    }

    private static function normalize_skill( $skill ) {
        $s = strtolower( trim( wp_strip_all_tags( $skill ) ) );
        $s = str_replace( array( '\\', '"', "'" ), '', $s );
        $s = preg_replace( '/\s+/', ' ', $s );
        return $s;
    }

    private static function synonyms_map() {
        return array(
            'api' => 'rest api', 'restful api' => 'rest api', 'rest api integration' => 'rest api',
            'restful apis' => 'rest api', 'vue' => 'vue.js', 'postgres' => 'postgresql',
            'db' => 'mysql', 'database' => 'mysql', 'sql' => 'mysql', 'wp' => 'wordpress',
            'woo commerce' => 'woocommerce', 'git version control' => 'git', 'gitlab ci' => 'gitlab',
            'wordpress plugin development' => 'wordpress plugin', 'plugin development' => 'wordpress plugin',
            'theme development' => 'wordpress theme', 'responsive' => 'responsive design',
            'help desk' => 'it helpdesk', 'service desk support' => 'service desk', 'tickets' => 'ticketing system',
            'ticketing' => 'ticketing system', 'incident mgmt' => 'incident management',
            'o365' => 'office 365', 'm365' => 'microsoft 365', 'office365' => 'office 365', 'microsoft365' => 'microsoft 365',
            'azure active directory' => 'azure ad', 'activedirectory' => 'active directory',
            'user provisioning' => 'user account management', 'password reset' => 'user account management',
            'remote desktop' => 'remote support', 'rdp' => 'remote support',
            'anydesk' => 'remote support', 'teamviewer' => 'remote support',
            'tcp/ip' => 'ip', 'ip address' => 'ip', 'vpn client' => 'vpn',
            'lan' => 'networking', 'wan' => 'networking',
            'mobile devices' => 'mobile device management', 'mdm' => 'mobile device management',
            'endpoint manager' => 'intune', 'microsoft intune' => 'intune',
        );
    }

    private static function canonicalize( $name ) {
        $name = self::normalize_skill( $name );
        $syn = self::synonyms_map();
        if ( isset( $syn[ $name ] ) ) { return $syn[ $name ]; }
        return $name;
    }

    private static function extract_text_from_gemini( $decoded ) {
        if ( ! is_array( $decoded ) ) { return ''; }
        if ( empty( $decoded['candidates'] ) || ! is_array( $decoded['candidates'] ) ) { return ''; }
        foreach ( $decoded['candidates'] as $cand ) {
            if ( isset( $cand['content']['parts'] ) && is_array( $cand['content']['parts'] ) ) {
                $texts = array();
                foreach ( $cand['content']['parts'] as $part ) {
                    if ( isset( $part['text'] ) && is_string( $part['text'] ) ) { $texts[] = $part['text']; }
                }
                if ( ! empty( $texts ) ) { return implode( "\n", $texts ); }
            }
        }
        return '';
    }

    private static function extract_json_string( $text ) {
        $text = trim( $text );
        $text = preg_replace( '/^```[a-zA-Z0-9]*\n|\n```$/', '', $text );
        $start = strpos( $text, '{' );
        $end   = strrpos( $text, '}' );
        if ( $start === false || $end === false || $end <= $start ) { return $text; }
        return substr( $text, $start, $end - $start + 1 );
    }

    private static function fallback_stub( $cv_url, $job_description ) {
        set_transient( 'smarthire_hr_last_fallback', 1, 60 );
        return array(
            'match_score' => 0.0,
            'ai_summary'  => 'AI analysis unavailable (API/config issue). Score set to 0.',
            'details'     => array('mode' => 'api_fallback'),
        );
    }
} 