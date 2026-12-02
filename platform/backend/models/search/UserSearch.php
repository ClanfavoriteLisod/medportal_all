<?php

namespace backend\models\search;

use common\models\User;
use Yii;
use yii\data\ActiveDataProvider;

class UserSearch extends User
{
    /** Имя роли RBAC для фильтра */
    public $role;

    public function rules()
    {
        return [
            [['id', 'status'], 'integer'],
            [['username', 'role', 'auth_source'], 'safe'],
        ];
    }

    public function search(array $params): ActiveDataProvider
    {
        $query = User::find();

        $dataProvider = new ActiveDataProvider([
            'query' => $query,
            'sort' => [
                'defaultOrder' => ['username' => SORT_ASC],
                'attributes' => ['id', 'username', 'auth_source', 'status', 'created_at'],
            ],
            'pagination' => ['pageSize' => 30],
        ]);

        $this->load($params);

        if (!$this->validate()) {
            return $dataProvider;
        }

        $query->andFilterWhere(['id' => $this->id, 'status' => $this->status, 'auth_source' => $this->auth_source]);
        $query->andFilterWhere(['like', 'username', $this->username]);

        if ($this->role !== null && $this->role !== '') {
            $query->andWhere(['id' => Yii::$app->authManager->getUserIdsByRole($this->role)]);
        }

        return $dataProvider;
    }
}
